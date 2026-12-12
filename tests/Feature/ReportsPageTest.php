<?php

use App\Livewire\Reports\Index as ReportsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guests are sent to login', function () {
    $this->get('/reports')->assertRedirect('/login');
    Livewire::test(ReportsPage::class)->assertForbidden();
});

test('front desk cannot open the reports page or use its component', function () {
    $desk = User::factory()->frontDesk()->create();

    $this->actingAs($desk)->get('/reports')->assertForbidden();
    Livewire::actingAs($desk)->test(ReportsPage::class)->assertForbidden();
});

test('the admin can open the reports page and sees the four report tabs', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/reports')
        ->assertOk()
        ->assertSee('Reports')
        ->assertSee('Service & Income')
        ->assertSee('Expenses')
        ->assertSee('Salary')
        ->assertSee('Financial Summary');
});

test('the four reports are defined in order', function () {
    expect(array_keys(ReportsPage::REPORTS))->toBe(['income', 'expenses', 'salary', 'summary']);

    foreach (ReportsPage::REPORTS as $report) {
        expect($report)->toHaveKeys(['label', 'title', 'description', 'basis', 'built_in']);
    }
});

test('the sidebar link to reports is active for admins only', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/dashboard')
        ->assertSee(route('reports.index'), false);

    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')
        ->assertDontSee(route('reports.index'), false);
});

test('the page opens on the service and income report', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(ReportsPage::class)
        ->assertSet('report', 'income')
        ->assertSee('Service and Income Report')
        ->assertSee('Completed services and the income they brought in.');
});

test('each tab shows its own title, description and date basis', function () {
    $admin = User::factory()->admin()->create();

    foreach (ReportsPage::REPORTS as $key => $report) {
        $page = Livewire::actingAs($admin)->test(ReportsPage::class)
            ->set('report', $key)
            ->assertSee($report['title'])
            ->assertSee($report['description'])
            ->assertSee($report['basis']);

        // The income, expense and salary reports are built; the summary is a placeholder for now.
        if ($key === 'summary') {
            $page->assertSee('This report is built in Task '.$report['built_in']);
        }
    }
});

test('only one report is shown at a time', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(ReportsPage::class)
        ->assertSee('Service and Income Report')
        ->assertDontSee('Expense Report')
        ->assertDontSee('Salary Report')
        ->assertDontSee('Financial Summary Report')
        ->set('report', 'expenses')
        ->assertSee('Expense Report')
        ->assertDontSee('Service and Income Report')
        ->set('report', 'salary')
        ->assertSee('Salary Report')
        ->assertDontSee('Expense Report')
        ->set('report', 'summary')
        ->assertSee('Financial Summary Report')
        ->assertDontSee('Salary Report');
});

test('an unknown tab falls back to the service and income report', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(ReportsPage::class)
        ->set('report', 'nonsense')
        ->assertSee('Service and Income Report')
        ->assertDontSee('Expense Report');

    $this->actingAs($admin)->get('/reports?report=nonsense')->assertOk()->assertSee('Service and Income Report');
});

test('the selected tab is kept in the page address', function () {
    $admin = User::factory()->admin()->create();

    Livewire::withQueryParams(['report' => 'salary'])->actingAs($admin)->test(ReportsPage::class)
        ->assertSet('report', 'salary')
        ->assertSee('Salary Report');

    $this->actingAs($admin)->get('/reports?report=summary')->assertOk()->assertSee('Financial Summary Report');
});

test('the shared date filter is on every report', function () {
    $admin = User::factory()->admin()->create();

    foreach (array_keys(ReportsPage::REPORTS) as $key) {
        Livewire::actingAs($admin)->test(ReportsPage::class)
            ->set('report', $key)
            ->assertSee('Today')
            ->assertSee('This Week')
            ->assertSee('This Month')
            ->assertSee('Custom Range')
            ->assertSee('Showing');
    }
});

test('the reports page works with no data at all', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/reports')->assertOk();
});