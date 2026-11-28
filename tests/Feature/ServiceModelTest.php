<?php

use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('the services table has the expected columns', function () {
    expect(Schema::hasColumns('services', [
        'id', 'service_id', 'service_category_id', 'service_name',
        'duration', 'price', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

test('the table has a foreign key to service categories', function () {
    $linked = collect(Schema::getForeignKeys('services'))->contains(
        fn ($fk) => $fk['columns'] === ['service_category_id']
            && $fk['foreign_table'] === 'service_categories'
    );

    expect($linked)->toBeTrue();
});

test('the model is linked to the services table', function () {
    expect((new Service)->getTable())->toBe('services');
});

test('a service can be stored and retrieved with its category', function () {
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);

    Service::create([
        'service_category_id' => $category->id,
        'service_name' => 'Swedish Massage',
        'duration' => 60,
        'price' => 600,
    ]);

    $found = Service::where('service_id', 'S-001')->first();

    expect($found)->not->toBeNull()
        ->and($found->service_name)->toBe('Swedish Massage')
        ->and($found->duration)->toBe(60)
        ->and($found->price)->toBe('600.00')
        ->and($found->category->category_name)->toBe('Massage Services')
        ->and($found->category->category_id)->toBe('SC-001');
});

test('a category can list its services', function () {
    $massage = ServiceCategory::create(['category_name' => 'Massage Services']);
    $nails = ServiceCategory::create(['category_name' => 'Nail Care Services']);

    Service::factory()->count(2)->create(['service_category_id' => $massage->id]);
    Service::factory()->create(['service_category_id' => $nails->id]);

    expect($massage->services)->toHaveCount(2)
        ->and($nails->services)->toHaveCount(1);
});

test('service ids are generated in order', function () {
    $first = Service::factory()->create();
    $second = Service::factory()->create();
    $third = Service::factory()->create();

    expect($first->service_id)->toBe('S-001')
        ->and($second->service_id)->toBe('S-002')
        ->and($third->service_id)->toBe('S-003');
});

test('numbering continues from the latest service', function () {
    Service::factory()->create(['service_id' => 'S-009']);

    expect(Service::factory()->create()->service_id)->toBe('S-010');
});

test('numbering grows past three digits', function () {
    Service::factory()->create(['service_id' => 'S-999']);

    expect(Service::factory()->create()->service_id)->toBe('S-1000');
});

test('service ids must be unique', function () {
    Service::factory()->create();

    expect(fn () => Service::factory()->create(['service_id' => 'S-001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('the service id cannot be set through mass assignment', function () {
    $category = ServiceCategory::factory()->create();

    $service = Service::create([
        'service_id' => 'S-500',
        'service_category_id' => $category->id,
        'service_name' => 'Facial',
        'price' => 500,
    ]);

    expect($service->service_id)->toBe('S-001');
});

test('the same service can exist with different durations', function () {
    $category = ServiceCategory::factory()->create();

    Service::create(['service_category_id' => $category->id, 'service_name' => 'Swedish Massage', 'duration' => 60, 'price' => 600]);
    Service::create(['service_category_id' => $category->id, 'service_name' => 'Swedish Massage', 'duration' => 90, 'price' => 850]);

    expect(Service::where('service_name', 'Swedish Massage')->count())->toBe(2);
});

test('duration is optional', function () {
    $category = ServiceCategory::factory()->create();

    $service = Service::create([
        'service_category_id' => $category->id,
        'service_name' => 'Consultation',
        'price' => 0,
    ]);

    expect($service->fresh()->duration)->toBeNull();
});

test('prices keep two decimal places', function () {
    $category = ServiceCategory::factory()->create();

    $service = Service::create([
        'service_category_id' => $category->id,
        'service_name' => 'Hand Massage',
        'duration' => 20,
        'price' => 199.5,
    ]);

    expect($service->fresh()->price)->toBe('199.50');
});

test('a service must belong to an existing category', function () {
    expect(fn () => Service::create([
        'service_category_id' => 9999,
        'service_name' => 'Orphan',
        'price' => 100,
    ]))->toThrow(QueryException::class);
});

test('a category that has services cannot be deleted', function () {
    $service = Service::factory()->create();

    expect(fn () => $service->category->delete())->toThrow(QueryException::class);

    expect(ServiceCategory::count())->toBe(1);
});

test('the starter seeder creates the sample services once', function () {
    $this->seed(\Database\Seeders\ServiceSeeder::class);
    $this->seed(\Database\Seeders\ServiceSeeder::class);

    expect(Service::count())->toBe(6)
        ->and(ServiceCategory::count())->toBe(3)
        ->and(Service::where('service_name', 'Manicure')->first()->category->category_name)->toBe('Nail Care Services');
});