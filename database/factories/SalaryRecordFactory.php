<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class SalaryRecordFactory extends Factory
{
    public function definition(): array
    {
        $start = now()->subMonthNoOverflow()->startOfMonth();

        return [
            'employee_id' => Employee::factory(),
            'pay_period_start' => $start->format('Y-m-d'),
            'pay_period_end' => $start->copy()->addDays(14)->format('Y-m-d'),
            'basic_salary' => 10000,
            'total_commission' => 0,
            'allowance' => 0,
            'deductions' => 0,
            'payment_status' => PaymentStatus::Unpaid,
            'payment_date' => null,
            'notes' => null,
            'prepared_by' => User::factory(),
            'paid_by' => null,
        ];
    }

    public function paid(): static
    {
        return $this->state(fn () => [
            'payment_status' => PaymentStatus::Paid,
            'payment_date' => now()->format('Y-m-d'),
            'paid_by' => User::factory(),
        ]);
    }

    public function forPeriod(string $start, string $end): static
    {
        return $this->state(fn () => ['pay_period_start' => $start, 'pay_period_end' => $end]);
    }

    public function withCommission(string|int|float $amount): static
    {
        return $this->state(fn () => ['total_commission' => $amount]);
    }
}