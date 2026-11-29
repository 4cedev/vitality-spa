<?php

namespace Database\Factories;

use App\Models\ServiceTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Enums\PaymentStatus;
use App\Enums\ServiceLocation;
use App\Enums\TransactionType;
use App\Models\User;

/**
 * @extends Factory<ServiceTransaction>
 */
class ServiceTransactionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transacted_at' => now(),
            'transaction_type' => TransactionType::WalkIn,
            'scheduled_at' => null,
            'primary_customer_name' => fake()->name(),
            'number_of_customers' => 1,
            'service_location' => ServiceLocation::OnSite,
            'total_amount' => 0,
            'discount_amount' => 0,
            'net_amount' => 0,
            'payment_status' => PaymentStatus::Unpaid,
            'paid_at' => null,
            'created_by' => User::factory(),
        ];
    }

    public function appointment(): static
    {
        return $this->state(fn () => [
            'transaction_type' => TransactionType::Appointment,
            'scheduled_at' => now()->addDay(),
        ]);
    }

    public function paid(): static
    {
        return $this->state(fn () => [
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);
    }
}
