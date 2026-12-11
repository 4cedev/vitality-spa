<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\SalaryCalculator;

class SalaryRecord extends Model
{
    use HasFactory, SoftDeletes;

    public const ID_PREFIX = 'SAL-';
    public const ID_MIN_DIGITS = 4;

    // DECIMAL(10,2) cannot hold more than 99,999,999.99
    public const MAX_CENTS = 9999999999;

    public const MAX_PERIOD_DAYS = 366;
    public const EARLIEST_DATE = '2000-01-01';

    public const ALLOWANCE_NOTE_PATTERN = '/^Allowance: ₱([\d,]+\.\d{2}) × (\d+) days?\.(?: |$)/u';

    protected $table = 'salary_records';

    // The ID, total commission, net salary, payment fields and the users are set by the
    // system, never by mass assignment.
    protected $fillable = [
        'employee_id',
        'pay_period_start',
        'pay_period_end',
        'basic_salary',
        'allowance',
        'deductions',
        'notes',
    ];

    protected $attributes = [
        'total_commission' => 0,
        'allowance' => 0,
        'deductions' => 0,
        'net_salary' => 0,
        'payment_status' => 'unpaid',
    ];

    protected function casts(): array
    {
        return [
            'pay_period_start' => 'date:Y-m-d',
            'pay_period_end' => 'date:Y-m-d',
            'payment_date' => 'date:Y-m-d',
            'basic_salary' => 'decimal:2',
            'total_commission' => 'decimal:2',
            'allowance' => 'decimal:2',
            'deductions' => 'decimal:2',
            'net_salary' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'salary_id';
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where('payment_status', PaymentStatus::Unpaid->value);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('payment_status', PaymentStatus::Paid->value);
    }

    /**
     * Records whose pay period shares at least one day with the given dates.
     */
    public function scopeOverlapping(Builder $query, CarbonInterface|string $from, CarbonInterface|string $to): Builder
    {
        return $query
            ->where('pay_period_start', '<=', Carbon::parse($to)->format('Y-m-d'))
            ->where('pay_period_end', '>=', Carbon::parse($from)->format('Y-m-d'));
    }

    public function isPaid(): bool
    {
        return $this->payment_status === PaymentStatus::Paid;
    }

    public function periodLabel(): string
    {
        return $this->pay_period_start->format('M j, Y').' to '.$this->pay_period_end->format('M j, Y');
    }

    protected static function booted(): void
    {
        // Saving runs before every create and update, so the rules apply everywhere.
        static::saving(function (SalaryRecord $record) {
            $record->guardIntegrity();
        });

        static::creating(function (SalaryRecord $record) {
            if (blank($record->salary_id)) {
                $record->salary_id = static::nextSalaryId();
            }

            // The staff member who is signed in when the record is created.
            if (blank($record->prepared_by) && auth()->check()) {
                $record->prepared_by = auth()->id();
            }
        });

        static::deleting(function (SalaryRecord $record) {
            // Re-read the status from the database, so a copy that is out of date
            // (someone just paid it) cannot slip a paid record through.
            $current = DB::table('salary_records')->where('id', $record->id)->value('payment_status');

            if ($current === PaymentStatus::Paid->value) {
                throw new \DomainException('A paid salary record cannot be deleted.');
            }

            if (auth()->check()) {
                DB::table('salary_records')->where('id', $record->id)->update(['deleted_by' => auth()->id()]);
            }
        });
    }

    /**
     * One money field in whole centavos, refusing anything that is not a clean amount.
     */
    private function centsOf(string $field, string $label): int
    {
        $raw = $this->attributes[$field] ?? null;

        if ($raw === null || $raw === '') {
            throw new \DomainException("The {$label} is required.");
        }

        if (! is_numeric($raw)) {
            throw new \DomainException("The {$label} must be a number.");
        }

        $exact = (float) $raw * 100;
        $cents = (int) round($exact);

        if (abs($exact - $cents) > 0.0001) {
            throw new \DomainException("The {$label} can have at most two decimal places.");
        }

        if ($cents < 0) {
            throw new \DomainException("The {$label} cannot be negative.");
        }

        if ($cents > self::MAX_CENTS) {
            throw new \DomainException("The {$label} is too large.");
        }

        return $cents;
    }

    /**
     * The rules every saved salary record must follow. Forms show friendly messages
     * first; this is the safety net behind them.
     */
    protected function guardIntegrity(): void
    {
        // A paid salary is a permanent record of money that left the business.
        if ($this->exists
            && $this->getRawOriginal('payment_status') === PaymentStatus::Paid->value
            && $this->payment_status !== PaymentStatus::Paid) {
            throw new \DomainException('A paid salary record cannot be set back to unpaid.');
        }

        // Once paid, nothing about what was paid can change.
        if ($this->exists
            && $this->getRawOriginal('payment_status') === PaymentStatus::Paid->value
            && $this->isDirty(['employee_id', 'pay_period_start', 'pay_period_end', 'basic_salary', 'total_commission', 'allowance', 'deductions', 'net_salary', 'notes'])) {
            throw new \DomainException('A paid salary record cannot be changed.');
        }

        if (blank($this->employee_id)) {
            throw new \DomainException('The employee is required.');
        }

        // Pay period
        $start = $this->pay_period_start?->format('Y-m-d');
        $end = $this->pay_period_end?->format('Y-m-d');

        if ($start === null) {
            throw new \DomainException('The pay period start date is required.');
        }

        if ($end === null) {
            throw new \DomainException('The pay period end date is required.');
        }

        if ($start < self::EARLIEST_DATE) {
            throw new \DomainException('The pay period start date is not valid.');
        }

        if ($end < $start) {
            throw new \DomainException('The pay period cannot end before it starts.');
        }

        if ($this->pay_period_start->copy()->addDays(self::MAX_PERIOD_DAYS - 1)->format('Y-m-d') < $end) {
            throw new \DomainException('The pay period cannot be longer than '.self::MAX_PERIOD_DAYS.' days.');
        }

        // The same employee cannot be paid twice for the same day.
        if (! $this->exists || $this->isDirty(['employee_id', 'pay_period_start', 'pay_period_end'])) {
            $clash = static::query()
                ->where('employee_id', $this->employee_id)
                ->overlapping($start, $end)
                ->when($this->exists, fn ($query) => $query->where('id', '!=', $this->id))
                ->first();

            if ($clash) {
                throw new \DomainException("This employee already has salary record {$clash->salary_id} ({$clash->periodLabel()}) that overlaps this pay period.");
            }
        }

        // Amounts. The net salary is always worked out here, from its parts.
        $basic = $this->centsOf('basic_salary', 'basic salary');
        $commission = $this->centsOf('total_commission', 'total commission');
        $allowance = $this->centsOf('allowance', 'allowance');
        $deductions = $this->centsOf('deductions', 'deductions');

        $earnings = $basic + $commission + $allowance;

        if ($deductions > $earnings) {
            throw new \DomainException('The deductions cannot be more than the total earnings.');
        }

        $net = $earnings - $deductions;

        if ($net > self::MAX_CENTS) {
            throw new \DomainException('The net salary is too large.');
        }

        $this->attributes['net_salary'] = Money::format($net);

        // Payment
        if ($this->payment_status === PaymentStatus::Paid) {
            $today = now()->format('Y-m-d');
            $paidOn = $this->payment_date?->format('Y-m-d');

            if ($paidOn === null) {
                throw new \DomainException('A paid salary record needs a payment date.');
            }

            if (blank($this->paid_by)) {
                throw new \DomainException('A paid salary record needs to know who paid it.');
            }

            if ($paidOn > $today) {
                throw new \DomainException('The payment date cannot be in the future.');
            }

            if ($paidOn < $start) {
                throw new \DomainException('The payment date cannot be before the pay period starts.');
            }
        } else {
            // An unpaid record has no payment date and nobody who paid it.
            $this->payment_date = null;
            $this->paid_by = null;
        }
    }

    /**
     * SAL-0001, SAL-0002, ... Grows past four digits on its own (SAL-10000).
     * Deleted records are counted too, so a number is never given out twice.
     */
    public static function nextSalaryId(): string
    {
        $last = static::withTrashed()->orderByDesc('id')->value('salary_id');

        $number = $last ? (int) Str::after($last, self::ID_PREFIX) : 0;

        return self::ID_PREFIX
            .str_pad((string) ($number + 1), self::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Deletes (hides) an unpaid record and records who did it. The row is locked
     * first, so a payment recorded at the same instant cannot slip past the check.
     */
    public function deleteUnpaid(): void
    {
        DB::transaction(function () {
            static::query()->lockForUpdate()->findOrFail($this->id);

            // The deleting hook refuses paid records and records who deleted it.
            $this->delete();
        });

        $this->refresh();
    }

    /**
     * Salary records are never permanently removed.
     */
    public function forceDelete()
    {
        throw new \DomainException('Salary records are never permanently removed.');
    }

    /**
     * The line written into the notes when an allowance is given, for example
     * "Allowance: ₱150.00 × 10 days."
     */
    public static function allowanceNote(int $rateCents, int $days): string
    {
        return 'Allowance: ₱'.number_format($rateCents / 100, 2).' × '.$days.' '.Str::plural('day', $days).'.';
    }

    /**
     * Splits the notes into the automatic allowance line and what the owner typed.
     *
     * @return array{rate: int, days: int, user_notes: string, parsed: bool}
     */
    public function splitNotes(): array
    {
        $notes = (string) $this->notes;

        if (preg_match(self::ALLOWANCE_NOTE_PATTERN, $notes, $found)) {
            return [
                'rate' => Money::cents(str_replace(',', '', $found[1])),
                'days' => (int) $found[2],
                'user_notes' => trim(substr($notes, strlen($found[0]))),
                'parsed' => true,
            ];
        }

        return ['rate' => 0, 'days' => 0, 'user_notes' => trim($notes), 'parsed' => false];
    }

    /**
     * Why this record cannot be paid yet, or null if it can.
     */
    public function paymentBlocker(): ?string
    {
        if ($this->isPaid()) {
            return 'This salary record is already paid.';
        }

        try {
            $calc = SalaryCalculator::calculate($this->employee_id, $this->pay_period_start, $this->pay_period_end, 0);
        } catch (\DomainException) {
            return 'The pay period of this record is not valid.';
        }

        if (! $calc->isConsistent()) {
            return 'Some service commissions do not match the 30% rule, so payment cannot be recorded until they are corrected.';
        }

        if ($calc->commissionCents !== Money::cents($this->total_commission)) {
            return 'The commission saved on this record no longer matches the paid transactions in its pay period. Edit the record to refresh it before recording payment.';
        }

        return null;
    }

    /**
     * Records the payment. $expectedNet and $expectedVersion are what the person
     * reviewed on screen: if the record changed since, payment is refused.
     * Throws a DomainException with a readable message if payment is not possible.
     */
    public function recordPayment(User $payer, string $paymentDate, string|int|float $expectedNet, string $expectedVersion): void
    {
        DB::transaction(function () use ($payer, $paymentDate, $expectedNet, $expectedVersion) {
            // Lock the row so two people cannot record the payment at once.
            $locked = static::query()->lockForUpdate()->find($this->id);

            if (! $locked) {
                throw new \DomainException('That salary record no longer exists.');
            }

            if ($locked->isPaid()) {
                throw new \DomainException('This salary record is already paid.');
            }

            if ($locked->updated_at->format('Y-m-d H:i:s') !== $expectedVersion
                || Money::cents($locked->net_salary) !== Money::cents($expectedNet)) {
                throw new \DomainException('This salary record was changed after you opened it. Reload the page and review the latest figures before recording payment.');
            }

            if ($problem = $locked->paymentBlocker()) {
                throw new \DomainException($problem);
            }

            // The model checks the date and that someone is recorded as the payer.
            $locked->forceFill([
                'payment_status' => PaymentStatus::Paid->value,
                'payment_date' => $paymentDate,
                'paid_by' => $payer->id,
            ])->save();
        });

        $this->refresh();
    }
}