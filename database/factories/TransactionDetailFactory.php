<?php

namespace Database\Factories;

use App\Models\TransactionDetail;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;

/**
 * @extends Factory<TransactionDetail>
 */
class TransactionDetailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Sample amounts only. Task 5 adds the real calculation.
        return [
            'service_transaction_id' => ServiceTransaction::factory(),
            'service_id' => Service::factory(),
            'assigned_employee_id' => null,
            'duration' => 60,
            'service_price' => 600,
            'discount_amount' => 0,
            'net_amount' => 600,
            'commission' => 180,
            'service_status' => ServiceStatus::Pending,
            'started_at' => null,
            'ended_at' => null,
        ];
    }

    public function assignedTo(?Employee $employee = null): static
    {
        return $this->state(fn () => [
            'assigned_employee_id' => $employee?->id ?? Employee::factory(),
        ]);
    }

    public function inProgress(): static
    {
        return $this->state(fn () => [
            'service_status' => ServiceStatus::InProgress,
            'started_at' => now(),
        ]);
    }
}
