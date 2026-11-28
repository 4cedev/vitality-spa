<?php

namespace Database\Seeders;

use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Database\Seeder;

class ServiceSeeder extends Seeder
{
    public function run(): void
    {
        // [category, service name, duration in minutes, price]
        // Prices are sample values. Replace them with your real prices later.
        $services = [
            ['Massage Services', 'Swedish Massage', 60, 600],
            ['Massage Services', 'Swedish Massage', 90, 850],
            ['Massage Services', 'Swedish Massage', 120, 1100],
            ['Body Scrub Services', 'Sea Salt Body Scrub', 90, 900],
            ['Nail Care Services', 'Manicure', 45, 250],
            ['Nail Care Services', 'Pedicure', 60, 300],
        ];

        foreach ($services as [$categoryName, $name, $duration, $price]) {
            $category = ServiceCategory::firstOrCreate(['category_name' => $categoryName]);

            Service::firstOrCreate(
                [
                    'service_category_id' => $category->id,
                    'service_name' => $name,
                    'duration' => $duration,
                ],
                ['price' => $price],
            );
        }
    }
}