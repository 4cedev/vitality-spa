<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Service extends Model
{
    use HasFactory;

    public const ID_PREFIX = 'S-';
    public const ID_MIN_DIGITS = 3;

    protected $table = 'services';

    // service_id is deliberately NOT fillable: it is always generated.
    protected $fillable = [
        'service_category_id',
        'service_name',
        'duration',
        'price',
    ];

    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'price' => 'decimal:2',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'service_id';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }

    protected static function booted(): void
    {
        static::creating(function (Service $service) {
            if (blank($service->service_id)) {
                $service->service_id = static::nextServiceId();
            }
        });
    }

    /**
     * S-001, S-002, ... Grows past three digits on its own (S-1000).
     */
    public static function nextServiceId(): string
    {
        $last = static::query()->orderByDesc('id')->value('service_id');

        $number = $last ? (int) Str::after($last, self::ID_PREFIX) : 0;

        return self::ID_PREFIX
            .str_pad((string) ($number + 1), self::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
    }

    public function transactionDetails(): HasMany
    {
        return $this->hasMany(TransactionDetail::class, 'service_id');
    }
}