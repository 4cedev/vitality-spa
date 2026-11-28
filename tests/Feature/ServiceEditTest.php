<?php

use App\Livewire\Services\Edit;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function editService(User $admin, Service $service, array $values)
{
    $component = Livewire::actingAs($admin)->test(Edit::class, ['service' => $service]);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

function serviceInCategory(string $category = 'Massage Services', array $overrides = []): Service
{
    $cat = ServiceCategory::firstOrCreate(['category_name' => $category]);

    return Service::create(array_merge([
        'service_category_id' => $cat->id,
        'service_name' => 'Swedish Massage',
        'duration' => 60,
        'price' => 600,
    ], $overrides));
}

test('guests are sent to login', function () {
    $service = serviceInCategory();

    $this->get(route('services.edit', $service))->assertRedirect('/login');
});

test('front desk cannot open or submit the edit form', function () {
    $user = User::factory()->frontDesk()->create();
    $service = serviceInCategory();

    $this->actingAs($user)->get(route('services.edit', $service))->assertForbidden();
    Livewire::actingAs($user)->test(Edit::class, ['service' => $service])->assertForbidden();
});

test('the form loads the existing information', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    Livewire::actingAs($admin)->test(Edit::class, ['service' => $service])
        ->assertSet('service_name', 'Swedish Massage')
        ->assertSet('service_category_id', (string) $service->service_category_id)
        ->assertSet('duration', '60')
        ->assertSet('price', '600.00');
});

test('the edit page shows the service and its id', function () {
    $admin = User::factory()->admin()->create();
    serviceInCategory();

    $this->actingAs($admin)->get('/services/S-001/edit')
        ->assertOk()
        ->assertSee('S-001')
        ->assertSee('Swedish Massage')
        ->assertSee('Save changes');
});

test('admin can update every field including the category', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();
    $nails = ServiceCategory::create(['category_name' => 'Nail Care Services']);

    editService($admin, $service, [
        'service_name' => 'Gel Manicure',
        'service_category_id' => $nails->id,
        'duration' => 75,
        'price' => '1,250.50',
    ])->assertHasNoErrors()->assertRedirect(route('services.show', $service));

    $fresh = $service->fresh();

    expect($fresh->service_name)->toBe('Gel Manicure')
        ->and($fresh->service_category_id)->toBe($nails->id)
        ->and($fresh->category->category_name)->toBe('Nail Care Services')
        ->and($fresh->duration)->toBe(75)
        ->and($fresh->price)->toBe('1250.50')
        ->and(session('status'))->toContain('Gel Manicure')->toContain('S-001')->toContain('updated');
});

test('the service id never changes when editing', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['service_name' => 'Renamed Service'])->assertHasNoErrors();

    expect($service->fresh()->service_id)->toBe('S-001')
        ->and(property_exists(Edit::class, 'service_id'))->toBeFalse();
});

test('editing one service does not touch the others', function () {
    $admin = User::factory()->admin()->create();
    $first = serviceInCategory();
    $second = serviceInCategory('Massage Services', ['service_name' => 'Other Service']);

    editService($admin, $first, ['service_name' => 'Changed Name', 'price' => 999]);

    expect($second->fresh()->service_name)->toBe('Other Service')
        ->and($second->fresh()->price)->toBe('600.00');
});

test('required fields are still required when editing', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['service_name' => '  ', 'service_category_id' => '', 'price' => ''])
        ->assertHasErrors(['service_name' => 'required', 'service_category_id' => 'required', 'price' => 'required']);

    expect($service->fresh()->service_name)->toBe('Swedish Massage');
});

test('the category must exist', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['service_category_id' => 9999])
        ->assertHasErrors(['service_category_id' => 'exists']);

    expect($service->fresh()->service_category_id)->not->toBe(9999);
});

test('duration and price are validated when editing', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    foreach (['0', '1441', '60.5', 'abc'] as $bad) {
        editService($admin, $service, ['duration' => $bad])->assertHasErrors(['duration']);
    }

    foreach (['0', '-100', 'abc', '10.999', '100000000'] as $bad) {
        editService($admin, $service, ['price' => $bad])->assertHasErrors(['price']);
    }

    $fresh = $service->fresh();

    expect($fresh->duration)->toBe(60)
        ->and($fresh->price)->toBe('600.00');
});

test('names with unsupported characters are rejected', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['service_name' => '<script>alert(1)</script>'])
        ->assertHasErrors(['service_name' => 'regex']);

    expect($service->fresh()->service_name)->toBe('Swedish Massage');
});

test('duration can be cleared', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['duration' => ''])->assertHasNoErrors();

    expect($service->fresh()->duration)->toBeNull();
});

test('input is trimmed and spaces collapsed', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['service_name' => '   Hot    Stone   Massage  ', 'price' => '₱ 1,100'])
        ->assertHasNoErrors();

    $fresh = $service->fresh();

    expect($fresh->service_name)->toBe('Hot Stone Massage')
        ->and($fresh->price)->toBe('1100.00');
});

test('a service cannot become a duplicate of another service', function () {
    $admin = User::factory()->admin()->create();
    serviceInCategory();
    $second = serviceInCategory('Massage Services', ['service_name' => 'Swedish Massage', 'duration' => 90, 'price' => 850]);

    editService($admin, $second, ['duration' => 60])->assertHasErrors(['service_name']);
    editService($admin, $second, ['service_name' => '  swedish MASSAGE ', 'duration' => 60])->assertHasErrors(['service_name']);

    expect($second->fresh()->duration)->toBe(90);
});

test('a service is not a duplicate of itself', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, ['price' => 700])->assertHasNoErrors();

    expect($service->fresh()->price)->toBe('700.00');
});

test('the same name is allowed with a different duration or category', function () {
    $admin = User::factory()->admin()->create();
    serviceInCategory();
    $second = serviceInCategory('Massage Services', ['service_name' => 'Hilot', 'duration' => 60]);
    $other = ServiceCategory::create(['category_name' => 'Body Scrub Services']);

    editService($admin, $second, ['service_name' => 'Swedish Massage', 'duration' => 90])->assertHasNoErrors();
    editService($admin, $second, ['service_name' => 'Swedish Massage', 'duration' => 60, 'service_category_id' => $other->id])
        ->assertHasNoErrors();
});

test('saving without changes says so', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();

    editService($admin, $service, [])->assertHasNoErrors();

    expect(session('status'))->toContain('No changes');
});

test('updates are reflected on the list and details pages', function () {
    $admin = User::factory()->admin()->create();
    $service = serviceInCategory();
    $nails = ServiceCategory::create(['category_name' => 'Nail Care Services']);

    editService($admin, $service, [
        'service_name' => 'Deep Tissue Massage',
        'service_category_id' => $nails->id,
        'duration' => 45,
        'price' => 750,
    ]);

    $this->actingAs($admin)->get('/services')
        ->assertSee('Deep Tissue Massage')
        ->assertSee('Nail Care Services')
        ->assertSee('45 minutes')
        ->assertSee('₱750.00')
        ->assertDontSee('Swedish Massage');

    $this->actingAs($admin)->get('/services/S-001')
        ->assertSee('Deep Tissue Massage')
        ->assertDontSee('Swedish Massage');
});

test('the details page shows the confirmation message', function () {
    $admin = User::factory()->admin()->create();
    serviceInCategory();

    $this->actingAs($admin)
        ->withSession(['status' => 'Swedish Massage (S-001) was updated.'])
        ->get('/services/S-001')
        ->assertSee('was updated.');
});

test('unknown or malformed service ids give a 404', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/services/S-999/edit')->assertNotFound();
    $this->actingAs($admin)->get('/services/abc/edit')->assertNotFound();
});