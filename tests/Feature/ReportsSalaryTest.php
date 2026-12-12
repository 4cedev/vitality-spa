<?php

use App\Livewire\Reports\Index as ReportsHome;
use App\Livewire\Reports\Salary as SalaryReportPage;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\User;
use App\Support\Money;
use App\Support\ReportRange;
use App\Support\SalaryReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

function slrRecord(string $name, string $start, string $end, array $amounts = [], ?string $paidOn = null): SalaryRecord
{
    $employee = Employee::factory()->create(['full_name' => $name]);

    $record = SalaryRecord::factory()->forPeriod($start, $end)->create(array_merge([
        'employee_id' => $employee->id,
        'basic_salary' => 5000,
    ], $amounts));

    if ($paidOn) {
        $record->forceFill(['payment_status' => 'paid', 'payment_date' => $paidOn, 'paid_by' => User::factory()->create()->id])->save();
    }

    return $record->fresh();
}

function slrPage(string $from = '2026-11-01', string $to = '2026-11-30', ?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())
        ->test(SalaryReportPage::class, ['from' => $from, 'to' => $to]);
}

test('guests and front desk cannot use the salary report', function () {
    Livewire::test(SalaryReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertForbidden();

    Livewire::actingAs(User::factory()->frontDesk()->create())
        ->test(SalaryReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertForbidden();
});

test('the period cannot be changed from the browser', function () {
    expect(fn () => slrPage()->set('to', '2030-01-01'))->toThrow(Exception::class);
});

test('the records show employee, pay period, every component, status and payment date', function () {
    slrRecord('Maria Santos', '2026-11-01', '2026-11-15', [
        'basic_salary' => 5000, 'total_commission' => '240.50', 'allowance' => 1500, 'deductions' => '125.25',
    ], '2026-11-20');

    slrPage()
        ->assertSee('Salary records')
        ->assertSee('SAL-0001')
        ->assertSee(route('salaries.show', SalaryRecord::first()), false)
        ->assertSee('Maria Santos')
        ->assertSee('EMP-001')
        ->assertSee('Nov 1, 2026 to Nov 15, 2026')
        ->assertSee('₱5,000.00')
        ->assertSee('₱240.50')
        ->assertSee('₱1,500.00')
        ->assertSee('₱125.25')
        ->assertSee('₱6,615.25')
        ->assertSee('Paid')
        ->assertSee('Nov 20, 2026');
});

test('the summary separates paid from unpaid records', function () {
    slrRecord('Paid Person', '2026-11-01', '2026-11-15', ['basic_salary' => 4000], '2026-11-20');
    slrRecord('Unpaid Person', '2026-11-16', '2026-11-30', ['basic_salary' => 5500]);
    slrRecord('Second Unpaid Person', '2026-11-16', '2026-11-30', ['basic_salary' => 3000]);

    slrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 3 && $s['net'] === 1250000
            && $s['paid'] === 400000 && $s['paid_count'] === 1
            && $s['unpaid'] === 850000 && $s['unpaid_count'] === 2)
        ->assertSee('Total net salary')
        ->assertSee('₱12,500.00')
        ->assertSee('₱4,000.00')
        ->assertSee('₱8,500.00')
        ->assertSee('1 record')
        ->assertSee('2 records');
});

test('commission, allowance and deductions totals match the saved records', function () {
    slrRecord('Maria Santos', '2026-11-01', '2026-11-15', ['basic_salary' => 5000, 'total_commission' => 300, 'allowance' => 1500, 'deductions' => 200]);
    slrRecord('Ana Reyes', '2026-11-16', '2026-11-30', ['basic_salary' => 4000, 'total_commission' => '450.50', 'allowance' => 0, 'deductions' => '100.25']);

    $page = slrPage()
        ->assertViewHas('summary', fn ($s) => $s['basic'] === 900000 && $s['commission'] === 75050
            && $s['allowance'] === 150000 && $s['deductions'] === 30025 && $s['net'] === 1095025 && $s['reconciles'])
        ->assertSee('Salary components')
        ->assertSee('₱9,000.00')
        ->assertSee('₱750.50')
        ->assertSee('₱1,500.00')
        ->assertSee('− ₱300.25')
        ->assertSee('₱10,950.25')
        ->assertDontSee('do not add up');

    $records = SalaryRecord::query()->get();

    expect($page->viewData('summary')['commission'])->toBe($records->sum(fn ($r) => Money::cents($r->total_commission)))
        ->and($page->viewData('summary')['allowance'])->toBe($records->sum(fn ($r) => Money::cents($r->allowance)))
        ->and($page->viewData('summary')['deductions'])->toBe($records->sum(fn ($r) => Money::cents($r->deductions)))
        ->and($page->viewData('summary')['net'])->toBe($records->sum(fn ($r) => Money::cents($r->net_salary)));
});

test('the net salary of every record equals the saved computation', function () {
    slrRecord('Maria Santos', '2026-11-01', '2026-11-15', ['basic_salary' => 5000, 'total_commission' => '240.00', 'allowance' => 1500, 'deductions' => '125.50']);

    $records = slrPage()->viewData('records');

    foreach ($records as $record) {
        expect(Money::cents($record->net_salary))->toBe(
            Money::cents($record->basic_salary) + Money::cents($record->total_commission) + Money::cents($record->allowance) - Money::cents($record->deductions)
        );
    }

    expect($records->first()->net_salary)->toBe('6614.50');
});

test('a warning appears when the saved net salaries do not add up', function () {
    $record = slrRecord('Maria Santos', '2026-11-01', '2026-11-15');

    slrPage()->assertDontSee('do not add up');

    // Something changed the data directly, behind the application's back.
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL refuses the inconsistent net by itself, which is the intended protection.');
    }

    DB::table('salary_records')->where('id', $record->id)->update(['net_salary' => 1]);

    slrPage()
        ->assertViewHas('summary', fn ($s) => $s['reconciles'] === false)
        ->assertSee('do not add up to their basic salary, commission, allowance and deductions');
});

test('the default shows records whose pay period overlaps the dates', function () {
    slrRecord('Before Person', '2026-09-01', '2026-09-15');
    slrRecord('Straddle Start Person', '2026-10-25', '2026-11-05');
    slrRecord('Inside Person', '2026-11-10', '2026-11-20');
    slrRecord('Straddle End Person', '2026-11-25', '2026-12-05');
    slrRecord('After Person', '2026-12-10', '2026-12-20');

    slrPage()
        ->assertSet('basis', 'period')
        ->assertSee('Straddle Start Person')
        ->assertSee('Inside Person')
        ->assertSee('Straddle End Person')
        ->assertDontSee('Before Person')
        ->assertDontSee('After Person')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 3);
});

test('the pay period filter includes records that touch the first or last day', function () {
    slrRecord('Ends On The First', '2026-10-16', '2026-11-01');
    slrRecord('Starts On The Last', '2026-11-30', '2026-12-10');
    slrRecord('Ends The Day Before', '2026-10-16', '2026-10-31');
    slrRecord('Starts The Day After', '2026-12-01', '2026-12-10');

    slrPage()
        ->assertSee('Ends On The First')
        ->assertSee('Starts On The Last')
        ->assertDontSee('Ends The Day Before')
        ->assertDontSee('Starts The Day After');

    slrPage('2026-11-15', '2026-11-15')->assertViewHas('summary', fn ($s) => $s['count'] === 0);
});

test('the payment date view shows only paid records paid within the period', function () {
    slrRecord('Paid In Range', '2026-10-01', '2026-10-15', [], '2026-11-02');
    slrRecord('Paid Before Range', '2026-09-16', '2026-09-30', [], '2026-10-31');
    slrRecord('Paid After Range', '2026-10-16', '2026-10-31', [], '2026-12-01');
    slrRecord('Still Unpaid', '2026-11-01', '2026-11-15');

    slrPage()->call('setBasis', 'payment')
        ->assertSet('basis', 'payment')
        ->assertSee('Paid In Range')
        ->assertDontSee('Paid Before Range')
        ->assertDontSee('Paid After Range')
        ->assertDontSee('Still Unpaid')
        ->assertSee('Unpaid records have no payment date, so they are not included here.')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 1 && $s['unpaid'] === 0 && $s['paid'] === 500000);

    // The same records, found by pay period instead.
    slrPage()->assertSee('Still Unpaid')->assertDontSee('Paid In Range');
});

test('the screen says which basis it is using, and unknown ones are ignored', function () {
    slrRecord('Maria Santos', '2026-11-01', '2026-11-15');

    slrPage()
        ->assertSee('Show salary records by:')
        ->assertSee('Showing salary records whose pay period overlaps this period')
        ->call('setBasis', 'payment')
        ->assertSee('Showing paid salary records whose payment date is within this period.')
        ->call('setBasis', 'nonsense')
        ->assertSet('basis', 'payment');
});

test('paid and unpaid records are separated by the status filter', function () {
    slrRecord('Paid Person', '2026-11-01', '2026-11-15', [], '2026-11-20');
    slrRecord('Unpaid Person', '2026-11-16', '2026-11-30');

    slrPage()->call('setStatus', 'paid')->assertSet('status', 'paid')->assertSee('Paid Person')->assertDontSee('Unpaid Person')
        ->call('setStatus', 'unpaid')->assertSee('Unpaid Person')->assertDontSee('Paid Person')
        ->call('setStatus', 'all')->assertSee('Paid Person')->assertSee('Unpaid Person')
        ->call('setStatus', 'nonsense')->assertSet('status', 'all');
});

test('the status filter never changes the summary totals', function () {
    slrRecord('Paid Person', '2026-11-01', '2026-11-15', ['basic_salary' => 4000], '2026-11-20');
    slrRecord('Unpaid Person', '2026-11-16', '2026-11-30', ['basic_salary' => 5500]);

    slrPage()->call('setStatus', 'unpaid')
        ->assertViewHas('summary', fn ($s) => $s['net'] === 950000 && $s['paid'] === 400000 && $s['unpaid'] === 550000);
});

test('paid and unpaid are shown with the right badge and payment date', function () {
    $paid = slrRecord('Paid Person', '2026-11-01', '2026-11-15', [], '2026-11-20');
    $unpaid = slrRecord('Unpaid Person', '2026-11-16', '2026-11-30');

    $records = slrPage()->viewData('records');

    expect($records->firstWhere('id', $paid->id)->payment_status->value)->toBe('paid')
        ->and($records->firstWhere('id', $paid->id)->payment_date->format('Y-m-d'))->toBe('2026-11-20')
        ->and($records->firstWhere('id', $unpaid->id)->payment_status->value)->toBe('unpaid')
        ->and($records->firstWhere('id', $unpaid->id)->payment_date)->toBeNull();

    slrPage()->assertSee('Nov 20, 2026');
});

test('the records are newest pay period first', function () {
    slrRecord('Oldest Period', '2026-10-01', '2026-10-15');
    slrRecord('Newest Period', '2026-11-16', '2026-11-30');
    slrRecord('Middle Period', '2026-11-01', '2026-11-15');

    slrPage('2026-10-01', '2026-11-30')->assertSeeInOrder(['Newest Period', 'Middle Period', 'Oldest Period']);
});

test('the records are paginated fifteen per page and totals cover all of them', function () {
    foreach (range(1, 16) as $i) {
        slrRecord("Employee {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'));
    }

    slrPage('2026-01-01', '2026-12-31')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 16)
        ->assertSee('SAL-0016')
        ->assertDontSee('SAL-0001')
        ->call('gotoPage', 2)
        ->assertSee('SAL-0001');
});

test('an empty period shows a friendly message and zeros', function () {
    slrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 0 && $s['net'] === 0 && $s['reconciles'])
        ->assertSee('No salary records in this period')
        ->assertSee('₱0.00')
        ->assertDontSee('Salary components');

    slrPage()->call('setBasis', 'payment')->assertSee('No salaries were paid within these dates.');
});

test('a period that is not valid shows a message instead of results', function () {
    slrPage('2026-11-30', '2026-11-01')->assertViewHas('summary', null)->assertSee('Choose a valid period to see this report.');
});

test('deleted salary records never appear or count', function () {
    $this->actingAs(User::factory()->admin()->create());
    slrRecord('Kept Person', '2026-11-01', '2026-11-15', ['basic_salary' => 5000]);
    slrRecord('Mistaken Person', '2026-11-16', '2026-11-30', ['basic_salary' => 3000])->deleteUnpaid();

    slrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 1 && $s['net'] === 500000)
        ->assertSee('Kept Person')
        ->assertDontSee('Mistaken Person');
});

test('inactive employees still appear with their records', function () {
    $employee = Employee::factory()->inactive()->create(['full_name' => 'Gone Person']);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $employee->id]);

    slrPage()->assertSee('Gone Person');
});

test('the report totals agree with the salary list totals', function () {
    slrRecord('Paid Person', '2026-11-01', '2026-11-15', ['basic_salary' => 4000], '2026-11-20');
    slrRecord('Unpaid Person', '2026-11-16', '2026-11-30', ['basic_salary' => 5500]);

    $summary = slrPage()->viewData('summary');

    $list = Livewire::actingAs(User::factory()->admin()->create())
        ->test(\App\Livewire\Salaries\Index::class)
        ->set('tab', 'all')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-30')
        ->instance()->stats;

    expect($summary['net'])->toBe($list['all']['cents'])
        ->and($summary['paid'])->toBe($list['paid']['cents'])
        ->and($summary['unpaid'])->toBe($list['unpaid']['cents'])
        ->and($summary['count'])->toBe($list['all']['count']);
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    slrRecord('Maria Santos', '2026-11-01', '2026-11-15', ['basic_salary' => '1234567.89']);

    slrPage()->assertSee('₱1,234,567.89');
});

test('html in employee names is escaped', function () {
    slrRecord('<script>alert(1)</script>', '2026-11-01', '2026-11-15');

    slrPage()->assertDontSee('<script>alert(1)</script>', false);
});

test('the report class refuses an invalid period', function () {
    expect(fn () => new SalaryReport(ReportRange::resolve('custom', '2026-11-30', '2026-11-01')))
        ->toThrow(InvalidArgumentException::class);
});

test('the reports page shows the salary report for the selected period and tab', function () {
    $admin = User::factory()->admin()->create();
    slrRecord('December Person', '2026-12-01', '2026-12-05');
    slrRecord('November Person', '2026-11-01', '2026-11-15');

    $page = Livewire::actingAs($admin)->test(ReportsHome::class)
        ->set('report', 'salary')
        ->assertSee('Salary Report')
        ->assertSee('December Person')
        ->assertDontSee('November Person');

    $page->call('setPreset', 'custom')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('November Person')
        ->assertDontSee('December Person');

    $this->actingAs($admin)->get('/reports?report=salary&preset=custom&from=2026-11-01&to=2026-11-30')
        ->assertOk()->assertSee('November Person');
});

test('the salary report runs the same number of queries however many records are in the period', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/reports?report=salary&preset=custom&from=2026-01-01&to=2026-12-31')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        slrRecord("Small {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'));
    }

    $small = $countQueries();

    foreach (range(4, 12) as $i) {
        slrRecord("Large {$i}", Carbon::parse('2026-01-01')->addDays($i * 3)->format('Y-m-d'), Carbon::parse('2026-01-01')->addDays($i * 3 + 1)->format('Y-m-d'), [], '2026-06-01');
    }

    expect($countQueries())->toBe($small);
});