<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\ServiceLocation;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use App\Enums\ServiceStatus;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ServiceTransaction extends Model
{
    use HasFactory;

    public const ID_PREFIX = 'ST-';
    public const ID_MIN_DIGITS = 4;

    protected $table = 'service_transactions';

    // Only what a form legitimately fills in. The ID, amounts, payment fields and
    // created_by are set by the system, never by mass assignment.
    protected $fillable = [
        'transaction_type',
        'scheduled_at',
        'primary_customer_name',
        'number_of_customers',
        'service_location',
    ];

    // In-memory defaults that match the database defaults, so a freshly created
    // transaction is correct without reloading it.
    protected $attributes = [
        'payment_status' => 'unpaid',
        'number_of_customers' => 1,
        'total_amount' => 0,
        'discount_amount' => 0,
        'net_amount' => 0,
    ];

    protected function casts(): array
    {
        return [
            'transacted_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'paid_at' => 'datetime',
            'transaction_type' => TransactionType::class,
            'service_location' => ServiceLocation::class,
            'payment_status' => PaymentStatus::class,
            'number_of_customers' => 'integer',
            'total_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'transaction_id';
    }

    public function details(): HasMany
    {
        return $this->hasMany(TransactionDetail::class, 'service_transaction_id')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected static function booted(): void
    {
        static::creating(function (ServiceTransaction $transaction) {
            if (blank($transaction->transaction_id)) {
                $transaction->transaction_id = static::nextTransactionId();
            }

            if (blank($transaction->transacted_at)) {
                $transaction->transacted_at = now();
            }

            // The staff member who is signed in when the record is created.
            if (blank($transaction->created_by) && auth()->check()) {
                $transaction->created_by = auth()->id();
            }
        });
    }

    /**
     * ST-0001, ST-0002, ... Grows past four digits on its own (ST-10000).
     */
    public static function nextTransactionId(): string
    {
        $last = static::query()->orderByDesc('id')->value('transaction_id');

        $number = $last ? (int) Str::after($last, self::ID_PREFIX) : 0;

        return self::ID_PREFIX
            .str_pad((string) ($number + 1), self::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * A transaction accepts changes to its services until it has been paid.
     */
    public function isOpen(): bool
    {
        return $this->payment_status === PaymentStatus::Unpaid;
    }

    // DECIMAL(10,2) cannot hold more than 99,999,999.99
    public const MAX_TOTAL_CENTS = 9999999999;

    /**
     * Recomputes every line's amounts, then this transaction's totals from the lines.
     * The line discounts are the only source of truth: the transaction discount is
     * their sum, so nothing is ever counted twice. Cancelled lines are not counted.
     */
    public function recalculate(): void
    {
        $this->load('details');

        $total = 0;
        $discount = 0;

        foreach ($this->details as $detail) {
            $detail->applyAmounts();

            if ($detail->service_status !== ServiceStatus::Cancelled) {
                $price = Money::cents($detail->service_price);

                $total += $price;
                $discount += min(Money::cents($detail->discount_amount), $price);
            }
        }

        if ($total > self::MAX_TOTAL_CENTS) {
            throw new \OverflowException('The transaction total is too large.');
        }

        $this->forceFill([
            'total_amount' => Money::format($total),
            'discount_amount' => Money::format($discount),
            'net_amount' => Money::format($total - $discount),
        ])->save();
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /**
     * Why this transaction cannot be paid yet, or null if it can.
     */
    public function paymentBlocker(): ?string
    {
        $details = $this->details()->get();

        if ($details->isEmpty()) {
            return 'Add at least one service before recording payment.';
        }

        $open = $details->filter(fn ($detail) => in_array(
            $detail->service_status,
            [ServiceStatus::Pending, ServiceStatus::InProgress],
            true
        ))->count();

        if ($open > 0) {
            return $open === 1
                ? '1 service is still pending or in progress. Complete or cancel it before recording payment.'
                : "{$open} services are still pending or in progress. Complete or cancel them before recording payment.";
        }

        if (! $details->contains(fn ($detail) => $detail->service_status === ServiceStatus::Completed)) {
            return 'There is no completed service to charge for.';
        }

        return null;
    }

    /**
     * Records the payment for the whole transaction. $expectedNet is the amount the
     * cashier was looking at; it is only compared, never saved. Throws a
     * DomainException with a readable message if payment is not possible.
     */
    public function recordPayment(User $receiver, string|int|float $expectedNet): void
    {
        DB::transaction(function () use ($receiver, $expectedNet) {
            // Lock the row so two people cannot record the payment at once.
            $locked = static::query()->lockForUpdate()->findOrFail($this->id);

            if (! $locked->isOpen()) {
                throw new \DomainException('This transaction is already paid.');
            }

            if ($problem = $locked->paymentBlocker()) {
                throw new \DomainException($problem);
            }

            // Always charge the freshly calculated amount.
            $locked->recalculate();

            if (Money::cents($locked->net_amount) !== Money::cents($expectedNet)) {
                throw new \DomainException('The amount due has changed. Please review the new total and try again.');
            }

            $locked->forceFill([
                'payment_status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'paid_by' => $receiver->id,
            ])->save();
        });

        $this->refresh();
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('payment_status', PaymentStatus::Paid->value);
    }

    /**
     * Paid transactions whose payment time falls from the start of $from to the end
     * of $to (both days included, app timezone). This is the date Reports and Salary
     * count income and commission by.
     */
    public function scopePaidBetween(Builder $query, CarbonInterface|string $from, CarbonInterface|string $to): Builder
    {
        return $query
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereBetween('paid_at', [
                Carbon::parse($from)->format('Y-m-d').' 00:00:00',
                Carbon::parse($to)->format('Y-m-d').' 23:59:59',
            ]);
    }
}