<?php

namespace App\Models;

use App\Enums\ServiceStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\Money;

class TransactionDetail extends Model
{
    use HasFactory;

    protected $table = 'transaction_details';

    // net_amount, commission, status and session times are calculated or changed
    // by the system (Tasks 5 and 6), never by mass assignment.
    protected $fillable = [
        'service_id',
        'assigned_employee_id',
        'duration',
        'service_price',
        'discount_amount',
    ];

    protected $attributes = [
        'service_status' => 'pending',
        'discount_amount' => 0,
        'net_amount' => 0,
        'commission' => 0,
    ];

    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'service_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'commission' => 'decimal:2',
            'service_status' => ServiceStatus::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(ServiceTransaction::class, 'service_transaction_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    public const COMMISSION_PERCENT = 30;

    /**
     * Net = price - discount. Commission = 30% of the net, rounded half-up to the
     * centavo, and nothing for a cancelled service. Saved only if something changed.
     */
    public function applyAmounts(): void
    {
        $price = Money::cents($this->service_price);

        // A discount can never exceed the price, even if bad data got in.
        $discount = min(Money::cents($this->discount_amount), $price);
        $net = $price - $discount;

        $commission = $this->service_status === ServiceStatus::Cancelled
            ? 0
            : intdiv($net * self::COMMISSION_PERCENT + 50, 100);

        $this->forceFill([
            'net_amount' => Money::format($net),
            'commission' => Money::format($commission),
        ]);

        if ($this->isDirty()) {
            $this->save();
        }
    }

    /**
     * Moves the service to a new status, recording the start or end time.
     * Throws a DomainException with a readable message if the move is not allowed.
     */
    public function moveTo(ServiceStatus $to): void
    {
        if (! $this->service_status->canMoveTo($to)) {
            throw new \DomainException(sprintf(
                'This service is %s, so it cannot be changed to %s.',
                mb_strtolower($this->service_status->label()),
                mb_strtolower($to->label()),
            ));
        }

        if ($to === ServiceStatus::InProgress) {
            if (blank($this->assigned_employee_id)) {
                throw new \DomainException('Assign an employee before starting this service.');
            }

            $this->started_at = now();
        }

        if ($to === ServiceStatus::Completed) {
            $this->ended_at = now();
        }

        $this->service_status = $to;
        $this->save();
    }
}