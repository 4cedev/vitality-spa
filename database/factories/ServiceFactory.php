<?php

namespace Database\Factories;

use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\ServiceCategory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service_category_id' => ServiceCategory::factory(),
            'service_name' => fake()->unique()->words(2, true),
            'duration' => fake()->randomElement([30, 45, 60, 90, 120]),
            'price' => fake()->numberBetween(20, 200) * 10,
        ];
    }
}
