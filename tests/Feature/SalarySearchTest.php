<?php

use App\Livewire\Salaries\Index as FindSalaries;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

function findRecord(string $name, string $start, string $end, array $attributes = []): SalaryRecord
{
    $employee = Employee::factory()->create(['full_name' => $name]);

    return SalaryRecord::factory()->forPeriod($start, $end)->create(array_merge(['employee_id' => $employee->id], $attributes));
}

function findList(User $user)
{
    return Livewire::actingAs($user)->test(FindSalaries::class)->set('tab', 'all');
}

test('guests and front desk cannot use the salary list', function () {
    Livewire::test(FindSalaries::class)->assertForbidden();
    Livewire::actingAs(User::factory()->frontDesk()->create())->test(FindSalaries::class)->assertForbidden();
});

test('search finds records by part of the employee name', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');
    findRecord('Mario Dela Cruz', '2026-11-01', '2026-11-15');
    findRecord('Ana Reyes', '2026-11-01', '2026-11-15');

    findList($admin)->set('search', 'mar')
        ->assertSee('Maria Santos')
        ->assertSee('Mario Dela Cruz')
        ->assertDontSee('Ana Reyes');
});

test('search ignores capital letters and extra spaces', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');
    findRecord('Ana Reyes', '2026-11-01', '2026-11-15');

    findList($admin)->set('search', '  MARIA    santos ')
        ->assertSee('Maria Santos')
        ->assertDontSee('Ana Reyes');
});

test('search finds records by employee id and by salary id', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');   // EMP-001, SAL-0001
    findRecord('Ana Reyes', '2026-11-01', '2026-11-15');      // EMP-002, SAL-0002

    findList($admin)->set('search', 'EMP-002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
    findList($admin)->set('search', 'emp-002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
    findList($admin)->set('search', 'SAL-0001')->assertSee('Maria Santos')->assertDontSee('Ana Reyes');
    findList($admin)->set('search', '0002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
});

test('search finds a record that would be on another page', function () {
    $admin = User::factory()->admin()->create();

    foreach (range(1, 16) as $i) {
        findRecord("Employee {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'));
    }

    findList($admin)->set('search', 'SAL-0001')->assertSee('SAL-0001')->assertDontSee('SAL-0016');
});

test('percent and underscore are searched literally', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');

    findList($admin)->set('search', '%')->assertSee('No matching salary records');
    findList($admin)->set('search', '_')->assertSee('No matching salary records');
});

test('the pay period filter shows every record that overlaps the dates', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Before Person', '2026-09-01', '2026-09-15');
    findRecord('Straddle Start Person', '2026-10-25', '2026-11-05');
    findRecord('Inside Person', '2026-11-10', '2026-11-20');
    findRecord('Straddle End Person', '2026-11-25', '2026-12-05');
    findRecord('After Person', '2026-12-10', '2026-12-20');

    findList($admin)->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Straddle Start Person')
        ->assertSee('Inside Person')
        ->assertSee('Straddle End Person')
        ->assertDontSee('Before Person')
        ->assertDontSee('After Person');
});

test('the pay period filter includes records that touch the first or last chosen day', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Ends On The First', '2026-10-16', '2026-11-01');
    findRecord('Starts On The Last', '2026-11-30', '2026-12-10');
    findRecord('Ends The Day Before', '2026-10-16', '2026-10-31');
    findRecord('Starts The Day After', '2026-12-01', '2026-12-10');

    findList($admin)->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Ends On The First')
        ->assertSee('Starts On The Last')
        ->assertDontSee('Ends The Day Before')
        ->assertDontSee('Starts The Day After');
});

test('a single day shows the records that cover it, and one date alone works too', function () {
    $admin = User::factory()->admin()->create();
    findRecord('First Half Person', '2026-11-01', '2026-11-15');
    findRecord('Second Half Person', '2026-11-16', '2026-11-30');

    findList($admin)->set('dateFrom', '2026-11-15')->set('dateTo', '2026-11-15')
        ->assertSee('First Half Person')
        ->assertDontSee('Second Half Person');

    findList($admin)->set('dateFrom', '2026-11-20')
        ->assertSee('Second Half Person')
        ->assertDontSee('First Half Person');

    findList($admin)->set('dateTo', '2026-11-10')
        ->assertSee('First Half Person')
        ->assertDontSee('Second Half Person');
});

test('the quick buttons fill in this month and last month', function () {
    $admin = User::factory()->admin()->create();
    findRecord('November Person', '2026-11-01', '2026-11-30');
    findRecord('December Person', '2026-12-01', '2026-12-05');

    findList($admin)->call('quickRange', 'this_month')
        ->assertSet('dateFrom', '2026-12-01')->assertSet('dateTo', '2026-12-31')
        ->assertSee('December Person')->assertDontSee('November Person');

    findList($admin)->call('quickRange', 'last_month')
        ->assertSet('dateFrom', '2026-11-01')->assertSet('dateTo', '2026-11-30')
        ->assertSee('November Person')->assertDontSee('December Person');

    findList($admin)->call('quickRange', 'nonsense')->assertSet('dateFrom', '')->assertSet('dateTo', '');
});

test('impossible dates are ignored and an inverted range explains itself', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');

    findList($admin)->set('dateFrom', '2026-02-31')->set('dateTo', 'not a date')
        ->assertSee('Maria Santos')
        ->assertDontSee('Showing 1 of 1');

    findList($admin)->set('dateFrom', '2026-11-20')->set('dateTo', '2026-11-10')
        ->assertSee('The From date is later than the To date')
        ->assertSee('No matching salary records');
});

test('the payment tabs work together with search and dates', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Unpaid', '2026-11-01', '2026-11-15');
    findRecord('Maria Paid', '2026-10-01', '2026-10-15', ['payment_status' => 'paid', 'payment_date' => '2026-10-20', 'paid_by' => User::factory()->create()->id]);
    findRecord('Ana Unpaid', '2026-11-16', '2026-11-30');

    $page = Livewire::actingAs($admin)->test(FindSalaries::class)->set('search', 'maria');

    $page->assertSee('Maria Unpaid')->assertDontSee('Maria Paid')->assertDontSee('Ana Unpaid')
        ->assertSee('Unpaid (1)')->assertSee('Paid (1)')->assertSee('All (2)');

    $page->set('tab', 'paid')->assertSee('Maria Paid')->assertDontSee('Maria Unpaid');

    $page->set('tab', 'all')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Maria Unpaid')->assertDontSee('Maria Paid')->assertDontSee('Ana Unpaid');
});

test('the tab counts and the totals follow the search and dates', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15', ['basic_salary' => 5000]);
    findRecord('Ana Reyes', '2026-11-16', '2026-11-30', ['basic_salary' => 5500]);
    findRecord('Paid Person', '2026-10-01', '2026-10-15', ['basic_salary' => 4000, 'payment_status' => 'paid', 'payment_date' => '2026-10-20', 'paid_by' => User::factory()->create()->id]);

    Livewire::actingAs($admin)->test(FindSalaries::class)
        ->assertSee('Unpaid (2)')->assertSee('Paid (1)')->assertSee('All (3)')
        ->assertSee('₱10,500.00 still to pay across 2 records')
        ->set('search', 'ana')
        ->assertSee('Unpaid (1)')->assertSee('Paid (0)')->assertSee('All (1)')
        ->assertSee('₱5,500.00 still to pay across 1 record')
        ->assertSee('Showing 1 of 3 salary records')
        ->set('search', '')
        ->set('dateFrom', '2026-10-01')->set('dateTo', '2026-10-31')
        ->set('tab', 'all')
        ->assertSee('₱4,000.00 net salary across 1 record');
});

test('the totals are exact to the centavo', function () {
    $admin = User::factory()->admin()->create();
    findRecord('First Person', '2026-11-01', '2026-11-15', ['basic_salary' => '0.10']);
    findRecord('Second Person', '2026-11-16', '2026-11-30', ['basic_salary' => '0.20']);

    findList($admin)->assertSee('₱0.30 net salary across 2 records');
});

test('reset clears the search and dates and keeps the tab', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');
    findRecord('Ana Reyes', '2026-11-16', '2026-11-30');

    findList($admin)->set('search', 'ana')->set('dateFrom', '2026-11-20')->set('dateTo', '2026-11-25')
        ->call('resetFilters')
        ->assertSet('search', '')->assertSet('dateFrom', '')->assertSet('dateTo', '')
        ->assertSet('tab', 'all')
        ->assertSee('Maria Santos')->assertSee('Ana Reyes');
});

test('no matches shows a helpful state, not the no records state', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');

    findList($admin)->set('search', 'zzzz')
        ->assertSee('No matching salary records')
        ->assertDontSee('No salary records yet');
});

test('with no records at all there are no search controls', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/salaries')
        ->assertSee('No salary records yet')
        ->assertDontSee('Search by employee name')
        ->assertDontSee('Pay period from');
});

test('the filters are kept in the page address', function () {
    $admin = User::factory()->admin()->create();
    findRecord('Maria Santos', '2026-11-01', '2026-11-15');
    findRecord('Ana Reyes', '2026-11-16', '2026-11-30');

    Livewire::withQueryParams(['tab' => 'all', 'search' => 'ana', 'from' => '2026-11-01', 'to' => '2026-11-30'])
        ->actingAs($admin)->test(FindSalaries::class)
        ->assertSet('tab', 'all')->assertSet('search', 'ana')->assertSet('dateFrom', '2026-11-01')->assertSet('dateTo', '2026-11-30')
        ->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
});

test('deleted records never appear or count', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    findRecord('Kept Person', '2026-11-01', '2026-11-15');
    findRecord('Mistaken Person', '2026-11-16', '2026-11-30')->deleteUnpaid();

    findList($admin)->set('search', 'person')
        ->assertSee('Kept Person')->assertDontSee('Mistaken Person')
        ->assertSee('All (1)');
});

test('search and filters do not add queries as the records grow', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/salaries?tab=all&search=a&from=2026-01-01&to=2026-12-31')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        findRecord("Anna {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'));
    }

    $small = $countQueries();

    foreach (range(4, 12) as $i) {
        findRecord("Anna {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'));
    }

    expect($countQueries())->toBe($small);
});