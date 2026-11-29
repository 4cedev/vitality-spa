<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use HasFactory;

    public const ID_PREFIX = 'EMP-';
    public const ID_MIN_DIGITS = 3;

    // employee_id is deliberately NOT fillable: it is always generated.
    protected $fillable = [
        'full_name',
        'job_title',
        'birthdate',
        'gender',
        'contact_number',
        'email',
        'address',
    ];

    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Employee $employee) {
            if (blank($employee->employee_id)) {
                $employee->employee_id = static::nextEmployeeId();
            }
        });
    }

    protected $attributes = [
    'is_active' => true,
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * EMP-001, EMP-002, ... Grows past three digits on its own (EMP-1000).
     */
    public static function nextEmployeeId(): string
    {
        $last = static::query()->orderByDesc('id')->value('employee_id');

        $number = $last ? (int) Str::after($last, self::ID_PREFIX) : 0;

        return self::ID_PREFIX
            .str_pad((string) ($number + 1), self::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
    }

    public function getRouteKeyName(): string
    {
        return 'employee_id';
    }

    public function transactionDetails(): HasMany
    {
        return $this->hasMany(TransactionDetail::class, 'assigned_employee_id');
    }
}