<?php

use App\Models\Employee;
use App\Models\ServiceTransaction;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the demo data is consistent with every verify command', function () {
    $this->seed(DemoDataSeeder::class);

    expect(ServiceTransaction::count())->toBeGreaterThan(40)
        ->and(Employee::count())->toBe(5);

    foreach (['dashboard:verify', 'reports:verify', 'salary:verify', 'expenses:verify', 'timer:verify'] as $command) {
        $this->artisan($command)->assertSuccessful();
    }
});

test('the demo seeder will not add data on top of existing data', function () {
    $this->seed(DemoDataSeeder::class);
    $count = ServiceTransaction::count();

    $this->seed(DemoDataSeeder::class);

    expect(ServiceTransaction::count())->toBe($count);
});