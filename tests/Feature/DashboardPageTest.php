<?php

use App\Livewire\Dashboard\Index as DashboardPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The date is shown on the page, so pin the clock to keep the tests valid on any day.
    $this->travelTo(Carbon::parse('2026-12-15 09:30:00'));
});

function dashAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Owner Person']);
}

function dashDesk(): User
{
    return User::factory()->frontDesk()->create(['name' => 'Desk Person']);
}

test('guests are sent to login and cannot use the component', function () {
    $this->get('/dashboard')->assertRedirect('/login');

    Livewire::test(DashboardPage::class)->assertForbidden();
});

test('both roles can open the dashboard and see a welcome line', function () {
    $this->actingAs(dashAdmin())->get('/dashboard')
        ->assertOk()
        ->assertSee('Welcome back, Owner Person · Tuesday, December 15, 2026')
        ->assertSee('Administrator / Owner');

    $this->actingAs(dashDesk())->get('/dashboard')
        ->assertOk()
        ->assertSee('Welcome back, Desk Person · Tuesday, December 15, 2026')
        ->assertSee('Front Desk');
});

test('the dashboard uses the shared layout once and creates no duplicate layout', function () {
    foreach ([dashAdmin(), dashDesk()] as $user) {
        $html = $this->actingAs($user)->get('/dashboard')->assertOk()->getContent();

        expect(substr_count($html, '<html'))->toBe(1)
            ->and(substr_count($html, '<title>'))->toBe(1)
            ->and($html)->toContain('Vitality Spa')
            ->and($html)->toContain('<title>Dashboard');
    }
});

test('the administrator sees every section in order', function () {
    $this->actingAs(dashAdmin())->get('/dashboard')
        ->assertSeeInOrder(['Business overview', 'Service activity', 'Recent transactions', 'Financial overview']);
});

test('front desk sees the activity sections in order and no financial section', function () {
    $this->actingAs(dashDesk())->get('/dashboard')
        ->assertSeeInOrder(['Business overview', 'Service activity', 'Recent transactions'])
        ->assertDontSee('Financial overview');
});

test('the overview shows four cards to the administrator and two to front desk', function () {
    $this->actingAs(dashAdmin())->get('/dashboard')
        ->assertSee('Service income today')
        ->assertSee('Transactions today')
        ->assertSee('Services in progress')
        ->assertSee('Paid expenses today');

    $this->actingAs(dashDesk())->get('/dashboard')
        ->assertSee('Transactions today')
        ->assertSee('Services in progress')
        ->assertDontSee('Service income today')
        ->assertDontSee('Paid expenses today');
});

test('the service activity section has its three groups', function () {
    foreach ([dashAdmin(), dashDesk()] as $user) {
        $this->actingAs($user)->get('/dashboard')
            ->assertSee('Service activity')
            ->assertSee('Pending')
            ->assertSee('Nothing waiting to start')
            ->assertSee('In progress')
            ->assertSee('None right now')
            ->assertSee('Completed today')
            ->assertSee('None finished yet today')
            ->assertSee('Currently ongoing')
            ->assertSee('No services are in progress right now.')
            ->assertSee(route('sessions.index'), false);
    }
});

test('the financial overview lists its four figures and links to the reports', function () {
    $this->actingAs(dashAdmin())->get('/dashboard')
        ->assertSee('Financial overview')
        ->assertSee('Service income')
        ->assertSee('Paid expenses')
        ->assertSee('Paid salaries')
        ->assertSee('Cash balance')
        ->assertSee(e(route('reports.index', ['report' => 'summary', 'preset' => 'today'])), false);
});

test('recent transactions link to the full transactions list for both roles', function () {
    foreach ([dashAdmin(), dashDesk()] as $user) {
        $this->actingAs($user)->get('/dashboard')
            ->assertSee('Recent transactions')
            ->assertSee('View all transactions')
            ->assertSee(route('transactions.index'), false);
    }
});

test('front desk is never given anything from the administrator sections', function () {
    $html = $this->actingAs(dashDesk())->get('/dashboard')->assertOk()->getContent();

    foreach (['Financial overview', 'Service income today', 'Paid expenses today', 'Paid salaries', 'Cash balance', 'Salary', 'Employees', 'Administration'] as $text) {
        expect($html)->not->toContain($text);
    }

    foreach ([route('reports.index'), route('salaries.index'), route('users.index'), route('employees.index')] as $url) {
        expect($html)->not->toContain($url);
    }
});

test('the layout adapts to the screen size', function () {
    $admin = $this->actingAs(dashAdmin())->get('/dashboard')->assertOk();

    $admin->assertSee('sm:grid-cols-2', false)
        ->assertSee('xl:grid-cols-4', false)
        ->assertSee('md:grid-cols-3', false)
        ->assertSee('xl:grid-cols-3', false)
        ->assertSee('xl:col-span-2', false);

    $desk = $this->actingAs(dashDesk())->get('/dashboard')->assertOk();

    $desk->assertSee('sm:grid-cols-2', false)
        ->assertSee('md:grid-cols-3', false)
        ->assertSee('xl:col-span-3', false)
        ->assertDontSee('xl:grid-cols-4', false)
        ->assertDontSee('xl:col-span-2', false);
});

test('the sidebar navigation still works for each role', function () {
    $everyone = [route('dashboard'), route('transactions.index'), route('sessions.index'), route('services.index'), route('expenses.index')];
    $adminOnly = [route('employees.index'), route('salaries.index'), route('reports.index'), route('users.index'), route('service-categories.index')];

    $admin = $this->actingAs(dashAdmin())->get('/dashboard')->assertOk();

    foreach ([...$everyone, ...$adminOnly] as $url) {
        $admin->assertSee($url, false);
    }

    $desk = $this->actingAs(dashDesk())->get('/dashboard')->assertOk();

    foreach ($everyone as $url) {
        $desk->assertSee($url, false);
    }

    foreach ($adminOnly as $url) {
        $desk->assertDontSee($url, false);
    }
});

test('the names and text on the page are escaped', function () {
    $user = User::factory()->admin()->create(['name' => '<script>alert(1)</script>']);

    $this->actingAs($user)->get('/dashboard')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
});

test('the dashboard works with no data at all', function () {
    $this->actingAs(dashAdmin())->get('/dashboard')->assertOk()->assertSee('Business overview');
    $this->actingAs(dashDesk())->get('/dashboard')->assertOk()->assertSee('Business overview');
});

test('the dashboard component only gives front desk the cards without money', function () {
    $desk = Livewire::actingAs(dashDesk())->test(DashboardPage::class);
    $admin = Livewire::actingAs(dashAdmin())->test(DashboardPage::class);

    expect($desk->viewData('cards')->keys()->all())->toBe(['transactions', 'in_progress'])
        ->and($admin->viewData('cards')->keys()->all())->toBe(['income', 'transactions', 'in_progress', 'expenses']);
});