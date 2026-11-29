<?php

namespace App\Models;

use App\Enums\ServiceStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
}