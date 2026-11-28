<?php

use App\Livewire\Services\Index;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function sampleService(array $overrides = []): Service
{
    $category = ServiceCategory::firstOrCreate(['category_name' => 'Massage Services']);

    return Service::create(array_merge([
        'service_category_id' => $category->id,
        'service_name' => 'Swedish Massage',
        'duration' => 60,
        'price' => 600,
    ], $overrides));
}

test('guests are sent to login', function () {
    $service = sampleService();

    $this->get('/services')->assertRedirect('/login');
    $this->get(route('services.show', $service))->assertRedirect('/login');
});

test('front desk can view the services list and details', function () {
    $user = User::factory()->frontDesk()->create();
    $service = sampleService();

    $this->actingAs($user)->get('/services')->assertOk()->assertSee('Swedish Massage');
    $this->actingAs($user)->get(route('services.show', $service))->assertOk()->assertSee('Swedish Massage');
    Livewire::actingAs($user)->test(Index::class)->assertOk();
});

test('the table shows id, name, category, duration and price', function () {
    $admin = User::factory()->admin()->create();
    sampleService();
    sampleService(['service_name' => 'Swedish Massage', 'duration' => 90, 'price' => 850]);

    $this->actingAs($admin)->get('/services')
        ->assertOk()
        ->assertSee('S-001')
        ->assertSee('S-002')
        ->assertSee('Swedish Massage')
        ->assertSee('Massage Services')
        ->assertSee('60 minutes')
        ->assertSee('90 minutes')
        ->assertSee('₱600.00')
        ->assertSee('₱850.00');
});

test('prices show thousands separators and two decimals', function () {
    $admin = User::factory()->admin()->create();
    sampleService(['service_name' => 'Hilot', 'price' => 1100]);

    $this->actingAs($admin)->get('/services')->assertSee('₱1,100.00');
});

test('a missing duration shows a dash', function () {
    $admin = User::factory()->admin()->create();
    sampleService(['service_name' => 'Consultation', 'duration' => null]);

    $this->actingAs($admin)->get('/services')->assertOk()->assertSee('Consultation')->assertSee('—');
});

test('an empty state shows when there are no services', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/services')
        ->assertOk()
        ->assertSee('No services yet')
        ->assertSee('Create a service category first');
});

test('the empty state changes once a category exists', function () {
    $admin = User::factory()->admin()->create();
    ServiceCategory::create(['category_name' => 'Massage Services']);

    $this->actingAs($admin)->get('/services')
        ->assertSee('No services yet')
        ->assertSee('Services you add will appear here.')
        ->assertDontSee('Create a service category first');
});

test('admin sees view and edit links', function () {
    $admin = User::factory()->admin()->create();
    $service = sampleService();

    $this->actingAs($admin)->get('/services')
        ->assertSee(route('services.show', $service), false)
        ->assertSee(route('services.edit', $service), false);
});

test('front desk sees the view link but not the edit link', function () {
    $user = User::factory()->frontDesk()->create();
    $service = sampleService();

    $this->actingAs($user)->get('/services')
        ->assertSee(route('services.show', $service), false)
        ->assertDontSee(route('services.edit', $service), false);
});

test('only admin can open the edit page', function () {
    $service = sampleService();

    $this->actingAs(User::factory()->frontDesk()->create())
        ->get(route('services.edit', $service))->assertForbidden();

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('services.edit', $service))->assertOk()->assertSee('Swedish Massage');
});

test('the list is paginated ten per page', function () {
    $admin = User::factory()->admin()->create();
    Service::factory()->count(12)->create();

    Livewire::actingAs($admin)->test(Index::class)
        ->assertSee('S-010')
        ->assertDontSee('S-011');
});

test('the details page shows the complete service information', function () {
    $user = User::factory()->frontDesk()->create();
    $service = sampleService();

    $this->actingAs($user)->get(route('services.show', $service))
        ->assertOk()
        ->assertSee('S-001')
        ->assertSee('Swedish Massage')
        ->assertSee('Massage Services')
        ->assertSee('SC-001')
        ->assertSee('60 minutes')
        ->assertSee('₱600.00')
        ->assertSee('Back to Services');
});

test('the details page says when there is no fixed duration', function () {
    $user = User::factory()->frontDesk()->create();
    $service = sampleService(['service_name' => 'Consultation', 'duration' => null]);

    $this->actingAs($user)->get(route('services.show', $service))->assertSee('No fixed duration');
});

test('the edit button on the details page is for admins only', function () {
    $service = sampleService();

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('services.show', $service))
        ->assertSee(route('services.edit', $service), false);

    $this->actingAs(User::factory()->frontDesk()->create())
        ->get(route('services.show', $service))
        ->assertDontSee(route('services.edit', $service), false);
});

test('unknown or malformed service ids give a 404', function () {
    $user = User::factory()->admin()->create();

    $this->actingAs($user)->get('/services/S-999')->assertNotFound();
    $this->actingAs($user)->get('/services/abc')->assertNotFound();
});

test('html in service names is escaped', function () {
    $admin = User::factory()->admin()->create();
    $service = sampleService(['service_name' => '<script>alert(1)</script>']);

    $this->actingAs($admin)->get('/services')->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($admin)->get(route('services.show', $service))->assertDontSee('<script>alert(1)</script>', false);
});