<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class Expense extends Model
{
    use HasFactory, SoftDeletes;

    public const ID_PREFIX = 'EXP-';
    public const ID_MIN_DIGITS = 4;

    // DECIMAL(10,2) cannot hold more than 99,999,999.99
    public const MAX_AMOUNT_CENTS = 9999999999;

    protected $table = 'expenses';

    // expense_id, recorded_by and deleted_by are deliberately NOT fillable:
    // the system always sets them.
    protected $fillable = [
        'expense_date',
        'description',
        'category',
        'amount',
        'payment_status',
        'payment_date',
    ];

    protected $attributes = [
        'payment_status' => 'unpaid',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'payment_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'category' => ExpenseCategory::class,
            'payment_status' => PaymentStatus::class,
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'expense_id';
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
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

    protected static function booted(): void
    {
        // Saving runs before every create and update, so the rules apply everywhere.
        static::saving(function (Expense $expense) {
            $expense->guardIntegrity();
        });

        static::creating(function (Expense $expense) {
            if (blank($expense->expense_id)) {
                $expense->expense_id = static::nextExpenseId();
            }

            // The staff member who is signed in when the record is created.
            if (blank($expense->recorded_by) && auth()->check()) {
                $expense->recorded_by = auth()->id();
            }
        });

        static::deleting(function (Expense $expense) {
            // Re-read the status from the database, so a copy that is out of date
            // (someone just marked it paid) cannot slip a paid expense through.
            $current = DB::table('expenses')->where('id', $expense->id)->value('payment_status');

            if ($current === PaymentStatus::Paid->value) {
                throw new \DomainException('A paid expense cannot be deleted.');
            }

            if (auth()->check()) {
                DB::table('expenses')->where('id', $expense->id)->update(['deleted_by' => auth()->id()]);
            }
        });
    }

    /**
     * The rules every saved expense must follow. Forms show friendly messages first;
     * this is the safety net behind them.
     */
    protected function guardIntegrity(): void
    {
        // A paid expense is a permanent record of money that left the business.
        if ($this->exists
            && $this->getRawOriginal('payment_status') === PaymentStatus::Paid->value
            && $this->payment_status !== PaymentStatus::Paid) {
            throw new \DomainException('A paid expense cannot be set back to unpaid.');
        }

        if (blank($this->description)) {
            throw new \DomainException('The description is required.');
        }

        // The raw value is checked, because reading the cast would already round it.
        $raw = $this->attributes['amount'] ?? null;

        if (! is_numeric($raw)) {
            throw new \DomainException('The amount must be a number.');
        }

        $exact = (float) $raw * 100;
        $cents = (int) round($exact);

        if (abs($exact - $cents) > 0.0001) {
            throw new \DomainException('The amount can have at most two decimal places.');
        }

        if ($cents <= 0) {
            throw new \DomainException('The amount must be greater than zero.');
        }

        if ($cents > self::MAX_AMOUNT_CENTS) {
            throw new \DomainException('The amount is too large.');
        }

        $today = now()->format('Y-m-d');
        $expenseDate = $this->expense_date?->format('Y-m-d');

        if ($expenseDate === null) {
            throw new \DomainException('The expense date is required.');
        }

        if ($expenseDate > $today) {
            throw new \DomainException('The expense date cannot be in the future.');
        }

        if ($this->payment_status === PaymentStatus::Paid) {
            $paidOn = $this->payment_date?->format('Y-m-d');

            if ($paidOn === null) {
                throw new \DomainException('A paid expense needs a payment date.');
            }

            if ($paidOn > $today) {
                throw new \DomainException('The payment date cannot be in the future.');
            }

            if ($paidOn < $expenseDate) {
                throw new \DomainException('The payment date cannot be before the expense date.');
            }
        } else {
            // An unpaid expense has no payment date.
            $this->payment_date = null;
        }
    }

    /**
     * EXP-0001, EXP-0002, ... Grows past four digits on its own (EXP-10000).
     * Deleted expenses are counted too, so a number is never given out twice.
     */
    public static function nextExpenseId(): string
    {
        $last = static::withTrashed()->orderByDesc('id')->value('expense_id');

        $number = $last ? (int) Str::after($last, self::ID_PREFIX) : 0;

        return self::ID_PREFIX
            .str_pad((string) ($number + 1), self::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Deletes (hides) an unpaid expense and records who did it. The row is locked
     * first, so a payment recorded at the same instant cannot slip past the check.
     */
    public function deleteUnpaid(): void
    {
        DB::transaction(function () {
            static::query()->lockForUpdate()->findOrFail($this->id);

            // The deleting hook refuses paid expenses and records who deleted it.
            $this->delete();
        });

        $this->refresh();
    }

    /**
     * Expenses are never permanently removed.
     */
    public function forceDelete()
    {
        throw new \DomainException('Expenses are never permanently removed.');
    }

    /**
     * The Administrator sees every expense; Front Desk sees only the ones they recorded.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin() ? $query : $query->where('recorded_by', $user->id);
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->recorded_by === $user->id;
    }
    
    /**
     * Expenses by the day the money was actually spent, inclusive at both ends.
     * This is the date Reports should group spending by. Deleted expenses are
     * excluded automatically.
     */
    public function scopeSpentBetween(Builder $query, CarbonInterface|string $from, CarbonInterface|string $to): Builder
    {
        return $query->whereBetween('expense_date', [
            Carbon::parse($from)->format('Y-m-d'),
            Carbon::parse($to)->format('Y-m-d'),
        ]);
    }

    /**
     * Paid expenses by the day the money was handed over, inclusive at both ends.
     */
    public function scopePaidBetween(Builder $query, CarbonInterface|string $from, CarbonInterface|string $to): Builder
    {
        return $query
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereBetween('payment_date', [
                Carbon::parse($from)->format('Y-m-d'),
                Carbon::parse($to)->format('Y-m-d'),
            ]);
    }

    /**
     * The total of any expense query in whole centavos, added up by the database so
     * there are no rounding errors. Ordering is ignored, and deleted expenses are
     * excluded automatically.
     */
    public static function sumCents(Builder $query): int
    {
        $cents = $query->toBase()
            ->reorder()
            ->selectRaw('COALESCE(SUM(ROUND(amount * 100)), 0) as cents')
            ->value('cents');

        return (int) round((float) $cents);
    }
}