<?php

use App\Livewire\ServiceCategories\Index;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function addCategory(User $admin, string $name)
{
    return Livewire::actingAs($admin)->test(Index::class)
        ->call('create')
        ->set('category_name', $name)
        ->call('save');
}

test('guests are sent to login', function () {
    $this->get('/service-categories')->assertRedirect('/login');
});

test('front desk cannot open or use category management', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/service-categories')->assertForbidden();
    Livewire::actingAs($user)->test(Index::class)->assertForbidden();
});

test('admin sees the categories in a table', function () {
    $admin = User::factory()->admin()->create();
    ServiceCategory::create(['category_name' => 'Massage Services']);
    ServiceCategory::create(['category_name' => 'Nail Care Services']);

    $this->actingAs($admin)->get('/service-categories')
        ->assertOk()
        ->assertSee('SC-001')
        ->assertSee('Massage Services')
        ->assertSee('SC-002')
        ->assertSee('Nail Care Services')
        ->assertSee('Edit');
});

test('an empty state shows when there are no categories', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/service-categories')
        ->assertOk()
        ->assertSee('No categories yet');
});

test('there is no delete action', function () {
    $admin = User::factory()->admin()->create();
    ServiceCategory::create(['category_name' => 'Massage Services']);

    $this->actingAs($admin)->get('/service-categories')->assertDontSee('Delete');
});

test('admin can add a category and gets a generated id', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, 'Massage Services')
        ->assertHasNoErrors()
        ->assertSet('showForm', false)
        ->assertSee('Massage Services was added as SC-001.');

    $this->assertDatabaseHas('service_categories', [
        'category_id' => 'SC-001',
        'category_name' => 'Massage Services',
    ]);
});

test('category ids are generated one after another', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, 'First');
    addCategory($admin, 'Second');

    expect(ServiceCategory::orderBy('id')->pluck('category_id')->all())->toBe(['SC-001', 'SC-002']);
});

test('names are trimmed and repeated spaces collapsed', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, '   Body    Scrub   Services  ')->assertHasNoErrors();

    $this->assertDatabaseHas('service_categories', ['category_name' => 'Body Scrub Services']);
});

test('a name is required', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, '   ')->assertHasErrors(['category_name' => 'required']);

    expect(ServiceCategory::count())->toBe(0);
});

test('names have a minimum and maximum length', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, 'A')->assertHasErrors(['category_name' => 'min']);
    addCategory($admin, str_repeat('a', 101))->assertHasErrors(['category_name' => 'max']);
    addCategory($admin, str_repeat('a', 100))->assertHasNoErrors();
});

test('names with unsupported characters are rejected', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, '<script>alert(1)</script>')->assertHasErrors(['category_name' => 'regex']);
    addCategory($admin, 'Hair; DROP TABLE')->assertHasErrors(['category_name' => 'regex']);

    expect(ServiceCategory::count())->toBe(0);
});

test('names with common punctuation are accepted', function () {
    $admin = User::factory()->admin()->create();

    addCategory($admin, "Hair & Scalp (Men's), Spa-Care")->assertHasNoErrors();

    expect(ServiceCategory::count())->toBe(1);
});

test('duplicate names are rejected whatever the capitals or spacing', function () {
    $admin = User::factory()->admin()->create();
    ServiceCategory::create(['category_name' => 'Massage Services']);

    addCategory($admin, 'Massage Services')->assertHasErrors(['category_name']);
    addCategory($admin, 'massage services')->assertHasErrors(['category_name']);
    addCategory($admin, '  MASSAGE   SERVICES ')->assertHasErrors(['category_name']);

    expect(ServiceCategory::count())->toBe(1);
});

test('the edit form loads the category name', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->assertSet('showForm', true)
        ->assertSet('category_name', 'Massage Services')
        ->assertSee('The Category ID cannot be changed.');
});

test('admin can rename a category and its id stays the same', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);
    $other = ServiceCategory::create(['category_name' => 'Nail Care Services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->set('category_name', 'Massage & Wellness')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Massage & Wellness was updated.');

    $fresh = $category->fresh();

    expect($fresh->category_name)->toBe('Massage & Wellness')
        ->and($fresh->category_id)->toBe('SC-001')
        ->and($other->fresh()->category_name)->toBe('Nail Care Services');
});

test('a category can be renamed to a different spelling of its own name', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'massage services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->set('category_name', 'Massage Services')
        ->call('save')
        ->assertHasNoErrors();

    expect($category->fresh()->category_name)->toBe('Massage Services');
});

test('a category cannot be renamed to another categorys name', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);
    ServiceCategory::create(['category_name' => 'Nail Care Services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->set('category_name', 'nail care services')
        ->call('save')
        ->assertHasErrors(['category_name']);

    expect($category->fresh()->category_name)->toBe('Massage Services');
});

test('saving without changes says so', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('No changes were made');
});

test('cancel closes the form without saving', function () {
    $admin = User::factory()->admin()->create();
    $category = ServiceCategory::create(['category_name' => 'Massage Services']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $category->id)
        ->set('category_name', 'Changed')
        ->call('cancel')
        ->assertSet('showForm', false)
        ->assertSet('category_name', '');

    expect($category->fresh()->category_name)->toBe('Massage Services');
});

test('the sidebar link is shown to admins only', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/dashboard')->assertSee('Service Categories');

    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')->assertDontSee('Service Categories');
});