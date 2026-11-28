<?php

use App\Livewire\Services\Create;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function addService(User $admin, array $values)
{
    $component = Livewire::actingAs($admin)->test(Create::class);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

function massageCategory(): ServiceCategory
{
    return ServiceCategory::firstOrCreate(['category_name' => 'Massage Services']);
}

test('guests are sent to login', function () {
    $this->get('/services/create')->assertRedirect('/login');
});

test('front desk cannot open or submit the add form', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/services/create')->assertForbidden();
    Livewire::actingAs($user)->test(Create::class)->assertForbidden();
});

test('admin can open the form and sees the categories', function () {
    $admin = User::factory()->admin()->create();
    massageCategory();
    ServiceCategory::create(['category_name' => 'Nail Care Services']);

    $this->actingAs($admin)->get('/services/create')
        ->assertOk()
        ->assertSee('Save service')
        ->assertSee('Massage Services')
        ->assertSee('Nail Care Services');
});

test('the form asks for a category first when none exist', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/services/create')
        ->assertOk()
        ->assertSee('You need a category first')
        ->assertDontSee('Save service');
});

test('saving without any category is rejected', function () {
    $admin = User::factory()->admin()->create();

    addService($admin, ['service_name' => 'Facial', 'price' => 500])
        ->assertHasErrors(['service_category_id']);

    expect(Service::count())->toBe(0);
});

test('admin can add a service with all fields', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, [
        'service_name' => 'Swedish Massage',
        'service_category_id' => $category->id,
        'duration' => 60,
        'price' => 600,
    ])->assertHasNoErrors()->assertRedirect(route('services.index'));

    $service = Service::first();

    expect($service->service_id)->toBe('S-001')
        ->and($service->service_name)->toBe('Swedish Massage')
        ->and($service->service_category_id)->toBe($category->id)
        ->and($service->category->category_name)->toBe('Massage Services')
        ->and($service->duration)->toBe(60)
        ->and($service->price)->toBe('600.00')
        ->and(session('status'))->toContain('Swedish Massage')->toContain('S-001');
});

test('the services list shows the success message', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->withSession(['status' => 'Swedish Massage (S-001) was added.'])
        ->get('/services')
        ->assertSee('Swedish Massage (S-001) was added.');
});

test('service ids are generated one after another', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => 'First', 'service_category_id' => $category->id, 'price' => 100]);
    addService($admin, ['service_name' => 'Second', 'service_category_id' => $category->id, 'price' => 100]);

    expect(Service::orderBy('id')->pluck('service_id')->all())->toBe(['S-001', 'S-002']);
});

test('the category is required and must exist', function () {
    $admin = User::factory()->admin()->create();

    addService($admin, ['service_name' => 'Facial', 'price' => 500])
        ->assertHasErrors(['service_category_id' => 'required']);

    addService($admin, ['service_name' => 'Facial', 'price' => 500, 'service_category_id' => 9999])
        ->assertHasErrors(['service_category_id' => 'exists']);

    addService($admin, ['service_name' => 'Facial', 'price' => 500, 'service_category_id' => 'abc'])
        ->assertHasErrors(['service_category_id']);

    expect(Service::count())->toBe(0);
});

test('the name is required and length limited', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    $base = ['service_category_id' => $category->id, 'price' => 500];

    addService($admin, $base + ['service_name' => '   '])->assertHasErrors(['service_name' => 'required']);
    addService($admin, $base + ['service_name' => 'A'])->assertHasErrors(['service_name' => 'min']);
    addService($admin, $base + ['service_name' => str_repeat('a', 151)])->assertHasErrors(['service_name' => 'max']);
    addService($admin, $base + ['service_name' => str_repeat('a', 150)])->assertHasNoErrors();
});

test('names with unsupported characters are rejected', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => '<script>alert(1)</script>', 'service_category_id' => $category->id, 'price' => 500])
        ->assertHasErrors(['service_name' => 'regex']);

    expect(Service::count())->toBe(0);
});

test('names with common punctuation are accepted', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => "Hot Stone & Oil (Men's) + Scalp", 'service_category_id' => $category->id, 'price' => 500])
        ->assertHasNoErrors();

    expect(Service::count())->toBe(1);
});

test('names are trimmed and repeated spaces collapsed', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => '   Hot    Stone   Massage  ', 'service_category_id' => $category->id, 'price' => 500])
        ->assertHasNoErrors();

    $this->assertDatabaseHas('services', ['service_name' => 'Hot Stone Massage']);
});

test('duration is optional and saved as null when empty', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => 'Consultation', 'service_category_id' => $category->id, 'duration' => '', 'price' => 200])
        ->assertHasNoErrors();

    expect(Service::first()->duration)->toBeNull();
});

test('duration must be a whole number of minutes between 1 and 1440', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    $base = ['service_name' => 'Facial', 'service_category_id' => $category->id, 'price' => 500];

    foreach (['0', '-5', '1441', '60.5', 'abc'] as $bad) {
        addService($admin, $base + ['duration' => $bad])->assertHasErrors(['duration']);
    }

    expect(Service::count())->toBe(0);

    addService($admin, $base + ['duration' => '1'])->assertHasNoErrors();
    addService($admin, ['service_name' => 'Long Day Package'] + $base + ['duration' => '1440'])->assertHasNoErrors();

    expect(Service::count())->toBe(2);
});

test('the price is required', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => 'Facial', 'service_category_id' => $category->id, 'price' => ''])
        ->assertHasErrors(['price' => 'required']);

    expect(Service::count())->toBe(0);
});

test('the price must be a valid positive amount with at most two decimals', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    $base = ['service_name' => 'Facial', 'service_category_id' => $category->id];

    foreach (['0', '0.00', '-100', 'abc', '10.999', '100000000', '1.2.3'] as $bad) {
        addService($admin, $base + ['price' => $bad])->assertHasErrors(['price']);
    }

    expect(Service::count())->toBe(0);
});

test('the price accepts pesos, commas and decimals and stores two decimal places', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();

    addService($admin, ['service_name' => 'A Service', 'service_category_id' => $category->id, 'price' => '₱1,100.50'])->assertHasNoErrors();
    addService($admin, ['service_name' => 'B Service', 'service_category_id' => $category->id, 'price' => '850'])->assertHasNoErrors();
    addService($admin, ['service_name' => 'C Service', 'service_category_id' => $category->id, 'price' => '99999999.99'])->assertHasNoErrors();

    expect(Service::orderBy('id')->pluck('price')->all())->toBe(['1100.50', '850.00', '99999999.99']);
});

test('the same service cannot be registered twice', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    Service::create(['service_category_id' => $category->id, 'service_name' => 'Swedish Massage', 'duration' => 60, 'price' => 600]);

    addService($admin, ['service_name' => 'Swedish Massage', 'service_category_id' => $category->id, 'duration' => 60, 'price' => 700])
        ->assertHasErrors(['service_name']);

    addService($admin, ['service_name' => '  swedish   MASSAGE ', 'service_category_id' => $category->id, 'duration' => 60, 'price' => 700])
        ->assertHasErrors(['service_name']);

    expect(Service::count())->toBe(1);
});

test('the same service with no duration cannot be registered twice', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    Service::create(['service_category_id' => $category->id, 'service_name' => 'Consultation', 'duration' => null, 'price' => 200]);

    addService($admin, ['service_name' => 'Consultation', 'service_category_id' => $category->id, 'duration' => '', 'price' => 200])
        ->assertHasErrors(['service_name']);

    expect(Service::count())->toBe(1);
});

test('the same name is allowed with a different duration or category', function () {
    $admin = User::factory()->admin()->create();
    $category = massageCategory();
    $other = ServiceCategory::create(['category_name' => 'Body Scrub Services']);
    Service::create(['service_category_id' => $category->id, 'service_name' => 'Swedish Massage', 'duration' => 60, 'price' => 600]);

    addService($admin, ['service_name' => 'Swedish Massage', 'service_category_id' => $category->id, 'duration' => 90, 'price' => 850])
        ->assertHasNoErrors();

    addService($admin, ['service_name' => 'Swedish Massage', 'service_category_id' => $other->id, 'duration' => 60, 'price' => 600])
        ->assertHasNoErrors();

    expect(Service::count())->toBe(3);
});

test('the add button on the list is for admins only', function () {
    massageCategory();

    $this->actingAs(User::factory()->admin()->create())
        ->get('/services')->assertSee(route('services.create'), false);

    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/services')->assertDontSee(route('services.create'), false);
});