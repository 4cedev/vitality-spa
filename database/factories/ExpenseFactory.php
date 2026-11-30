<?php

namespace Database\Factories;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ExpenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'expense_date' => now()->subDays(fake()->numberBetween(0, 30))->format('Y-m-d'),
            'description' => fake()->words(3, true),
            'category' => fake()->randomElement(ExpenseCategory::cases()),
            'amount' => fake()->numberBetween(100, 5000),
            'payment_status' => PaymentStatus::Unpaid,
            'payment_date' => null,
            'recorded_by' => User::factory(),
        ];
    }

    public function paid(): static
    {
        return $this->state(fn () => [
            'payment_status' => PaymentStatus::Paid,
            'payment_date' => now()->format('Y-m-d'),
        ]);
    }
}