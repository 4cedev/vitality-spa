<?php

use App\Enums\ServiceStatus;
use App\Livewire\Dashboard\Index as FovDashboard;
use App\Livewire\Reports\Summary as FovReportSummary;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\DashboardStats;
use App\Support\FinancialSummary;
use App\Support\ReportRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
});

function fovPage(?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())->test(FovDashboard::class);
}

function fovFigures($page): array
{
    return $page->viewData('finance')['figures'];
}

// A paid transaction with one completed service (and optionally a cancelled one).
function fovIncome(string $paidAt, float|int $price, bool $withCancelled = false, ?string $payment = 'paid'): ServiceTransaction
{
    $transaction = ServiceTransaction::factory()->create([
        'transacted_at' => Carbon::parse($paidAt ?: '2026-12-16 08:00:00'),
        'payment_status' => $payment,
        'paid_at' => $payment === 'paid' ? Carbon::parse($paidAt) : null,
    ]);

    foreach ([[$price, ServiceStatus::Completed], [7777, ServiceStatus::Cancelled]] as $index => [$amount, $status]) {
        if ($index === 1 && ! $withCancelled) {
            continue;
        }

        TransactionDetail::factory()->create([
            'service_transaction_id' => $transaction->id,
            'service_id' => Service::factory()->create(['price' => $amount])->id,
            'assigned_employee_id' => Employee::factory()->create()->id,
            'service_price' => $amount,
            'discount_amount' => 0,
            'service_status' => $status,
            'net_amount' => 0,
            'commission' => 0,
        ]);
    }

    $transaction->recalculate();

    return $transaction->fresh();
}

function fovExpense(string $spent, float|int $amount, ?string $paidOn = null): Expense
{
    return Expense::factory()->create([
        'expense_date' => $spent,
        'amount' => $amount,
        'payment_status' => $paidOn ? 'paid' : 'unpaid',
        'payment_date' => $paidOn,
    ]);
}

function fovSalary(string $start, string $end, float|int $basic, ?string $paidOn = null): SalaryRecord
{
    $record = SalaryRecord::factory()->forPeriod($start, $end)->create(['basic_salary' => $basic]);

    if ($paidOn) {
        $record->forceFill(['payment_status' => 'paid', 'payment_date' => $paidOn, 'paid_by' => User::factory()->create()->id])->save();
    }

    return $record->fresh();
}

test('the administrator sees the financial overview and front desk does not', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/dashboard')
        ->assertOk()
        ->assertSee('Financial overview')
        ->assertSee('Service income')
        ->assertSee('Paid expenses')
        ->assertSee('Paid salaries')
        ->assertSee('Cash balance');

    $this->actingAs(User::factory()->frontDesk()->create())->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Financial overview')
        ->assertDontSee('Cash balance');

    expect(fovPage(User::factory()->frontDesk()->create())->viewData('finance'))->toBeNull();
});

test('front desk never triggers the financial queries', function () {
    fovIncome('2026-12-16 09:00:00', 1234);
    fovExpense('2026-12-16', 777, '2026-12-16');
    fovSalary('2026-12-01', '2026-12-15', 4000, '2026-12-16');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs(User::factory()->frontDesk()->create())->get('/dashboard')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower($sql));
    DB::disableQueryLog();

    expect($queries->contains(fn ($sql) => str_contains($sql, 'salary_records')))->toBeFalse()
        ->and($queries->contains(fn ($sql) => str_contains($sql, 'expenses')))->toBeFalse();
});

test('the balance is income less paid expenses less paid salaries for the day', function () {
    fovIncome('2026-12-16 09:00:00', 1200);
    fovExpense('2026-12-10', 300, '2026-12-16');
    fovSalary('2026-12-01', '2026-12-15', 500, '2026-12-16');

    fovPage()
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 120000 && $f['figures']['expenses'] === 30000
            && $f['figures']['salaries'] === 50000 && $f['figures']['balance'] === 40000)
        ->assertSee('₱1,200.00')
        ->assertSee('− ₱300.00')
        ->assertSee('− ₱500.00')
        ->assertSee('₱400.00')
        ->assertSee('Cash balance');
});

test('the balance is labelled as cash and never called profit', function () {
    fovIncome('2026-12-16 09:00:00', 500);

    fovPage()
        ->assertSee('Cash balance')
        ->assertSee('This is a cash balance: money actually received from services, less expenses and salaries actually paid in this period.', false)
        ->assertSee("It is not the spa's accounting net profit.", false)
        ->assertDontSee('Net profit')
        ->assertDontSee('Financial balance');
});

test('service income counts only transactions paid today and ignores cancelled services', function () {
    fovIncome('2026-12-15 23:59:59', 100);                // the day before
    fovIncome('2026-12-16 00:00:00', 200);                // the first moment of today
    fovIncome('2026-12-16 23:59:59', 400, true);          // the last moment, with a cancelled service
    fovIncome('2026-12-17 00:00:00', 800);                // the day after
    fovIncome('', 5000, false, 'unpaid');                 // completed but not paid

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 60000 && $f['figures']['income_count'] === 2);
});

test('only expenses paid today are deducted, by their payment date', function () {
    fovExpense('2026-12-10', 300, '2026-12-16');    // spent last week, paid today: counts
    fovExpense('2026-12-16', 200, '2026-12-16');    // spent and paid today: counts
    fovExpense('2026-12-16', 5000);                  // spent today, not paid: does not count
    fovExpense('2026-12-01', 700, '2026-12-15');    // paid yesterday: does not count

    // An expense cannot be saved as paid on a future date, so there is no "paid tomorrow" case.

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['expenses'] === 50000 && $f['figures']['expenses_count'] === 2);
});

test('only salaries paid today are deducted, by their payment date', function () {
    fovSalary('2026-11-01', '2026-11-15', 4000, '2026-12-16');    // paid today: counts
    fovSalary('2026-11-16', '2026-11-30', 3000, '2026-12-15');    // paid yesterday: does not count
    fovSalary('2026-12-01', '2026-12-15', 5500);                    // unpaid: does not count
    fovSalary('2026-12-01', '2026-12-10', 2000, '2026-12-16');    // an overlapping period for another employee, paid today: counts

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['salaries'] === 600000 && $f['figures']['salaries_count'] === 2);
});

test('unpaid expenses and salaries are never deducted but are listed for information', function () {
    fovIncome('2026-12-16 09:00:00', 1000);
    fovExpense('2026-12-16', 5000);
    fovExpense('2026-12-16', 250);
    // The day view lists unpaid salaries whose pay period covers the day, so this one includes today.
    fovSalary('2026-12-10', '2026-12-20', 4000);

    fovPage()
        ->assertViewHas('finance', fn ($f) => $f['figures']['expenses'] === 0 && $f['figures']['salaries'] === 0 && $f['figures']['balance'] === 100000)
        ->assertSee('Not paid yet, so not counted above:')
        ->assertSee('₱5,250.00 in 2 unpaid expenses spent in this period')
        ->assertSee('₱4,000.00 in 1 unpaid salary record for pay periods in this period');
});

test('the unpaid note is hidden when nothing is owed', function () {
    fovIncome('2026-12-16 09:00:00', 1000);

    fovPage()->assertDontSee('Not paid yet, so not counted above:');
});

test('a paid expense or salary moves into the balance', function () {
    $expense = fovExpense('2026-12-16', 5000);
    $salary = fovSalary('2026-12-01', '2026-12-15', 4000);

    $page = fovPage();

    expect(fovFigures($page)['balance'])->toBe(0);

    $expense->update(['payment_status' => 'paid', 'payment_date' => '2026-12-16']);
    $salary->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-16', 'paid_by' => User::factory()->create()->id])->save();

    $page->call('$refresh');

    expect(fovFigures($page))->toMatchArray(['expenses' => 500000, 'salaries' => 400000, 'balance' => -900000]);
});

test('a negative balance is shown as a shortfall in words', function () {
    fovIncome('2026-12-16 09:00:00', 1000);
    fovExpense('2026-12-16', 3000, '2026-12-16');

    fovPage()
        ->assertViewHas('finance', fn ($f) => $f['figures']['balance'] === -200000)
        ->assertSee('− ₱2,000.00')
        ->assertSee('Shortfall: more paid out than received in this period.');
});

test('a positive balance shows no shortfall note', function () {
    fovIncome('2026-12-16 09:00:00', 1000);

    fovPage()->assertDontSee('Shortfall');
});

test('commission is part of the salary and is never deducted again', function () {
    fovIncome('2026-12-16 09:00:00', 2000);

    $salary = SalaryRecord::factory()->forPeriod('2026-12-01', '2026-12-15')->create(['basic_salary' => 5000, 'total_commission' => 300, 'allowance' => 1500, 'deductions' => 200]);
    $salary->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-16', 'paid_by' => User::factory()->create()->id])->save();

    // 5,000 + 300 + 1,500 - 200 = 6,600 paid out. The 300 commission is not subtracted a second time.
    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['salaries'] === 660000 && $f['figures']['balance'] === 200000 - 660000);
});

test('the period switches between today and this month and says which it shows', function () {
    fovIncome('2026-12-16 09:00:00', 100);   // today
    fovIncome('2026-12-03 09:00:00', 900);   // earlier this month
    fovIncome('2026-11-20 09:00:00', 5000);  // last month

    $page = fovPage()
        ->assertSet('financePeriod', 'today')
        ->assertSee('Wednesday, December 16, 2026')
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 10000);

    $page->call('setFinancePeriod', 'month')
        ->assertSet('financePeriod', 'month')
        ->assertSee('December 2026')
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 100000);

    $page->call('setFinancePeriod', 'today')
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 10000);

    $page->call('setFinancePeriod', 'nonsense')->assertSet('financePeriod', 'today');
});

test('the period is kept in the page address, and an unknown value falls back to today', function () {
    fovIncome('2026-12-16 09:00:00', 100);
    fovIncome('2026-12-03 09:00:00', 900);

    Livewire::withQueryParams(['finance' => 'month'])->actingAs(User::factory()->admin()->create())->test(FovDashboard::class)
        ->assertSet('financePeriod', 'month')
        ->assertSee('December 2026')
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 100000);

    Livewire::withQueryParams(['finance' => 'nonsense'])->actingAs(User::factory()->admin()->create())->test(FovDashboard::class)
        ->assertViewHas('finance', fn ($f) => $f['period'] === 'today' && $f['figures']['income'] === 10000);
});

test('the dashboard agrees with the financial summary report for the same period', function () {
    fovIncome('2026-12-16 09:00:00', 1200, true);
    fovIncome('2026-12-03 09:00:00', 400);
    fovExpense('2026-12-10', 300, '2026-12-16');
    fovExpense('2026-12-05', 150, '2026-12-05');
    fovSalary('2026-12-01', '2026-12-15', 500, '2026-12-16');
    fovSalary('2026-11-01', '2026-11-30', 700, '2026-12-02');

    foreach (['today' => ['2026-12-16', '2026-12-16'], 'month' => ['2026-12-01', '2026-12-31']] as $period => [$from, $to]) {
        $dashboard = fovFigures(fovPage()->call('setFinancePeriod', $period));

        $report = Livewire::actingAs(User::factory()->admin()->create())
            ->test(FovReportSummary::class, ['from' => $from, 'to' => $to])
            ->viewData('figures');

        foreach (['income', 'income_count', 'expenses', 'expenses_count', 'salaries', 'salaries_count', 'balance'] as $key) {
            expect($dashboard[$key])->toBe($report[$key]);
        }
    }
});

test('the balance matches the underlying records', function () {
    fovIncome('2026-12-16 09:00:00', 500);
    fovIncome('2026-12-16 11:00:00', 1200.5);
    fovExpense('2026-12-06', 250.25, '2026-12-16');
    fovExpense('2026-12-08', 99.99, '2026-12-16');
    fovSalary('2026-12-01', '2026-12-15', 800, '2026-12-16');

    $income = (int) round((float) DB::table('service_transactions')->where('payment_status', 'paid')
        ->whereBetween('paid_at', ['2026-12-16 00:00:00', '2026-12-16 23:59:59'])->sum('net_amount') * 100);
    $expenses = (int) round((float) DB::table('expenses')->whereNull('deleted_at')->where('payment_status', 'paid')
        ->where('payment_date', '2026-12-16')->sum('amount') * 100);
    $salaries = (int) round((float) DB::table('salary_records')->whereNull('deleted_at')->where('payment_status', 'paid')
        ->where('payment_date', '2026-12-16')->sum('net_salary') * 100);

    expect($income)->toBe(170050)->and($expenses)->toBe(35024)->and($salaries)->toBe(80000);

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['income'] === $income
        && $f['figures']['expenses'] === $expenses
        && $f['figures']['salaries'] === $salaries
        && $f['figures']['balance'] === $income - $expenses - $salaries
        && $f['figures']['balance'] === 55026);   // 170,050 - 35,024 - 80,000 centavos
});

test('nothing is counted twice across adjacent days', function () {
    fovIncome('2026-12-15 23:59:59', 100);
    fovIncome('2026-12-16 00:00:00', 200);
    fovExpense('2026-12-14', 50, '2026-12-15');
    fovExpense('2026-12-14', 70, '2026-12-16');
    fovSalary('2026-12-01', '2026-12-10', 3000, '2026-12-15');
    fovSalary('2026-12-01', '2026-12-10', 4000, '2026-12-16');

    $yesterday = (new FinancialSummary(ReportRange::resolve('custom', '2026-12-15', '2026-12-15')))->figures();
    $today = (new FinancialSummary(ReportRange::resolve('custom', '2026-12-16', '2026-12-16')))->figures();
    $both = (new FinancialSummary(ReportRange::resolve('custom', '2026-12-15', '2026-12-16')))->figures();

    foreach (['income', 'expenses', 'salaries', 'balance'] as $key) {
        expect($yesterday[$key] + $today[$key])->toBe($both[$key]);
    }

    expect($both)->toMatchArray(['income' => 30000, 'expenses' => 12000, 'salaries' => 700000]);

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 20000 && $f['figures']['expenses'] === 7000 && $f['figures']['salaries'] === 400000);
});

test('an empty day shows zeros and no errors', function () {
    fovPage()
        ->assertViewHas('finance', fn ($f) => $f['figures']['income'] === 0 && $f['figures']['expenses'] === 0
            && $f['figures']['salaries'] === 0 && $f['figures']['balance'] === 0)
        ->assertSee('₱0.00')
        ->assertDontSee('Shortfall')
        ->assertDontSee('Not paid yet, so not counted above:');
});

test('deleted expenses and salary records are never counted', function () {
    $this->actingAs(User::factory()->admin()->create());
    fovExpense('2026-12-16', 5000)->deleteUnpaid();
    fovSalary('2026-12-01', '2026-12-15', 4000)->deleteUnpaid();

    fovPage()->assertViewHas('finance', fn ($f) => $f['figures']['expenses'] === 0
        && $f['notCounted']['unpaid_expenses']['count'] === 0 && $f['notCounted']['unpaid_salaries']['count'] === 0);
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    fovIncome('2026-12-16 09:00:00', 1234567.5);

    fovPage()->assertSee('₱1,234,567.50');
});

test('the link opens the financial summary for the same period', function () {
    $today = e(route('reports.index', ['report' => 'summary', 'preset' => 'today']));
    $page = fovPage()->assertSee($today, false);

    $month = e(route('reports.index', ['report' => 'summary', 'preset' => 'this_month']));
    $page->call('setFinancePeriod', 'month')->assertSee($month, false);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('reports.index', ['report' => 'summary', 'preset' => 'today']))
        ->assertOk()->assertSee('Financial balance');
});

test('the overview updates when the underlying records change and rolls over at midnight', function () {
    $this->travelTo(Carbon::parse('2026-12-15 23:50:00'));
    fovIncome('2026-12-15 23:30:00', 500);

    $page = fovPage();

    expect(fovFigures($page)['income'])->toBe(50000);

    fovIncome('2026-12-15 23:40:00', 250);
    $page->call('$refresh');

    expect(fovFigures($page)['income'])->toBe(75000);

    $this->travelTo(Carbon::parse('2026-12-16 00:05:00'));
    $page->call('$refresh');

    expect(fovFigures($page)['income'])->toBe(0);
});

test('the stats class can build the period for any day', function () {
    $stats = new DashboardStats(Carbon::parse('2026-11-10 15:00:00'));

    expect($stats->financialPeriod('today')->from)->toBe('2026-11-10')
        ->and($stats->financialPeriod('today')->to)->toBe('2026-11-10')
        ->and($stats->financialPeriod('month')->from)->toBe('2026-11-01')
        ->and($stats->financialPeriod('month')->to)->toBe('2026-11-30')
        ->and($stats->financialPeriod('nonsense')->from)->toBe('2026-11-10');
});

test('the financial overview keeps the same number of queries however many records there are', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/dashboard?finance=month')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        fovIncome('2026-12-0'.$i.' 09:00:00', 100);
        fovExpense('2026-12-0'.$i, 100, '2026-12-0'.$i);
    }

    fovSalary('2026-11-01', '2026-11-15', 500, '2026-12-02');

    $small = $countQueries();

    foreach (range(1, 10) as $i) {
        $day = '2026-12-0'.(($i % 9) + 1);   // December 1 to 9, always in the past

        fovIncome($day.' 09:00:00', 100);
        fovExpense($day, 100, $day);

        $period = '2026-10-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        fovSalary($period, $period, 100, '2026-12-05');
    }

    expect($countQueries())->toBe($small);
});