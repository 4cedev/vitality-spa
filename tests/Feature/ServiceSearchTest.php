<?php

use App\Livewire\ServiceCategories\Index as CategoryIndex;
use App\Livewire\Services\Create;
use App\Livewire\Services\Edit;
use App\Livewire\Services\Index;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function seedSpaMenu(): void
{
    $massage = ServiceCategory::create(['category_name' => 'Massage Services']);
    $scrub = ServiceCategory::create(['category_name' => 'Body Scrub Services']);
    $nails = ServiceCategory::create(['category_name' => 'Nail Care Services']);

    $rows = [
        [$massage, 'Swedish Massage', 60, 600],        // S-001
        [$massage, 'Swedish Massage', 90, 850],        // S-002
        [$scrub, 'Sea Salt Body Scrub', 90, 900],      // S-003
        [$nails, 'Manicure', 45, 250],                 // S-004
        [$nails, 'Pedicure', 60, 300],                 // S-005
    ];

    foreach ($rows as [$category, $name, $duration, $price]) {
        Service::create([
            'service_category_id' => $category->id,
            'service_name' => $name,
            'duration' => $duration,
            'price' => $price,
        ]);
    }
}

function serviceListAs(User $user)
{
    return Livewire::actingAs($user)->test(Index::class);
}

test('front desk can search and filter the services list', function () {
    $user = User::factory()->frontDesk()->create();
    seedSpaMenu();

    serviceListAs($user)
        ->set('search', 'mani')
        ->assertOk()
        ->assertSee('Manicure')
        ->assertDontSee('Pedicure');
});

test('search finds services by part of the name', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('search', 'swed')
        ->assertSee('S-001')
        ->assertSee('S-002')
        ->assertDontSee('Manicure')
        ->assertDontSee('Sea Salt Body Scrub');
});

test('search ignores capital letters and extra spaces', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('search', '  SEA   salt ')
        ->assertSee('Sea Salt Body Scrub')
        ->assertDontSee('Manicure');
});

test('search finds services by service id', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('search', 'S-002')->assertSee('S-002')->assertDontSee('S-001');
    serviceListAs($admin)->set('search', 's-002')->assertSee('S-002')->assertDontSee('S-001');
    serviceListAs($admin)->set('search', '002')->assertSee('S-002')->assertDontSee('S-001');
});

test('search finds a service that would be on another page', function () {
    $admin = User::factory()->admin()->create();
    Service::factory()->count(12)->create();

    serviceListAs($admin)->set('search', 'S-012')
        ->assertSee('S-012')
        ->assertDontSee('S-011');
});

test('the category filter shows only that categorys services', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();
    $nails = ServiceCategory::where('category_name', 'Nail Care Services')->first();

    serviceListAs($admin)->set('categoryFilter', (string) $nails->id)
        ->assertSee('Manicure')
        ->assertSee('Pedicure')
        ->assertDontSee('Swedish Massage')
        ->assertDontSee('Sea Salt Body Scrub');
});

test('search and category filter work together', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();
    $nails = ServiceCategory::where('category_name', 'Nail Care Services')->first();
    $massage = ServiceCategory::where('category_name', 'Massage Services')->first();

    serviceListAs($admin)->set('search', 'pedi')->set('categoryFilter', (string) $nails->id)
        ->assertSee('Pedicure')
        ->assertDontSee('Manicure');

    serviceListAs($admin)->set('search', 'pedi')->set('categoryFilter', (string) $massage->id)
        ->assertSee('No matching services');
});

test('reset clears the search and the category filter', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();
    $nails = ServiceCategory::where('category_name', 'Nail Care Services')->first();

    serviceListAs($admin)->set('search', 'mani')->set('categoryFilter', (string) $nails->id)
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('categoryFilter', '')
        ->assertSee('Swedish Massage')
        ->assertSee('Sea Salt Body Scrub')
        ->assertSee('Manicure')
        ->assertSee('Pedicure');
});

test('no matches shows a helpful empty state, not the no services state', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('search', 'zzzz')
        ->assertSee('No matching services')
        ->assertDontSee('No services yet');
});

test('an empty database still shows the no services state without search controls', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/services')
        ->assertSee('No services yet')
        ->assertDontSee('Search by service name or ID');
});

test('percent and underscore are searched literally', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('search', '%')->assertSee('No matching services');
    serviceListAs($admin)->set('search', '_')->assertSee('No matching services');
});

test('the header shows how many services match', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();
    $massage = ServiceCategory::where('category_name', 'Massage Services')->first();

    serviceListAs($admin)->assertSee('5 services registered');
    serviceListAs($admin)->set('categoryFilter', (string) $massage->id)->assertSee('Showing 2 of 5');
});

test('the category dropdown lists every category', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)
        ->assertSee('All categories')
        ->assertSee('Massage Services')
        ->assertSee('Body Scrub Services')
        ->assertSee('Nail Care Services');
});

test('an invalid category value is ignored', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();

    serviceListAs($admin)->set('categoryFilter', "abc' OR 1=1")
        ->assertSee('Swedish Massage')
        ->assertSee('Manicure');
});

test('search and category are kept in the page address', function () {
    $admin = User::factory()->admin()->create();
    seedSpaMenu();
    $nails = ServiceCategory::where('category_name', 'Nail Care Services')->first();

    Livewire::withQueryParams(['search' => 'Pedicure', 'category' => (string) $nails->id])
        ->actingAs($admin)
        ->test(Index::class)
        ->assertSet('search', 'Pedicure')
        ->assertSet('categoryFilter', (string) $nails->id)
        ->assertSee('Pedicure')
        ->assertDontSee('Manicure');
});

test('the services module works from beginning to end', function () {
    $admin = User::factory()->admin()->create();

    // 1. Nothing exists yet, and there is no category to put a service in.
    $this->actingAs($admin)->get('/services')
        ->assertOk()
        ->assertSee('No services yet')
        ->assertSee('Create a service category first');

    // 2. Create a category.
    Livewire::actingAs($admin)->test(CategoryIndex::class)
        ->call('create')
        ->set('category_name', 'Facial Services')
        ->call('save')
        ->assertHasNoErrors();

    $category = ServiceCategory::first();

    // 3. Add a service in it.
    Livewire::actingAs($admin)->test(Create::class)
        ->set('service_name', 'Facial Treatment')
        ->set('service_category_id', (string) $category->id)
        ->set('duration', '60')
        ->set('price', '1,200')
        ->call('save')
        ->assertHasNoErrors();

    $service = Service::first();

    expect($service->service_id)->toBe('S-001');

    // 4. It appears in the list with its category, duration and price.
    $this->actingAs($admin)->get('/services')
        ->assertSee('S-001')
        ->assertSee('Facial Treatment')
        ->assertSee('Facial Services')
        ->assertSee('60 minutes')
        ->assertSee('₱1,200.00');

    // 5. It can be found by name, by ID and by category.
    serviceListAs($admin)->set('search', 'facial')->assertSee('Facial Treatment');
    serviceListAs($admin)->set('search', 'S-001')->assertSee('Facial Treatment');
    serviceListAs($admin)->set('categoryFilter', (string) $category->id)->assertSee('Facial Treatment');

    // 6. Its details page works.
    $this->actingAs($admin)->get('/services/S-001')
        ->assertOk()
        ->assertSee('Facial Treatment')
        ->assertSee('SC-001');

    // 7. Edit it.
    Livewire::actingAs($admin)->test(Edit::class, ['service' => $service])
        ->set('service_name', 'Facial Deluxe')
        ->set('price', '1500')
        ->call('save')
        ->assertHasNoErrors();

    // 8. The change shows up in the list and in search, and the ID is unchanged.
    serviceListAs($admin)->set('search', 'deluxe')->assertSee('Facial Deluxe')->assertSee('₱1,500.00');
    serviceListAs($admin)->set('search', 'treatment')->assertSee('No matching services');

    expect(Service::first()->service_id)->toBe('S-001');

    // 9. Front Desk can look services up, but cannot add or edit.
    $frontDesk = User::factory()->frontDesk()->create();

    serviceListAs($frontDesk)->set('search', 'deluxe')->assertSee('Facial Deluxe');
    $this->actingAs($frontDesk)->get('/services/S-001')->assertOk();
    $this->actingAs($frontDesk)->get('/services/S-001/edit')->assertForbidden();
    $this->actingAs($frontDesk)->get('/services/create')->assertForbidden();
});