<?php

use App\Enums\ServiceStatus;
use App\Livewire\Reports\Index as ReportsHome;
use App\Livewire\Reports\Summary as SummaryPage;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\ExpenseReport;
use App\Support\FinancialSummary;
use App\Support\IncomeReport;
use App\Support\ReportRange;
use App\Support\SalaryReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-12 12:00:00'));
});

// A completed service in a transaction paid (or not) at the given time.
function finIncome(string $paidAt, float|int $price, string $category = 'Massage Services', string $payment = 'paid', ServiceStatus $status = ServiceStatus::Completed): TransactionDetail
{
    $cat = ServiceCategory::firstOrCreate(['category_name' => $category]);
    $service = Service::create(['service_category_id' => $cat->id, 'service_name' => 'Service '.uniqid(), 'duration' => 60, 'price' => $price]);

    $transaction = ServiceTransaction::factory()->create([
        'payment_status' => $payment,
        'paid_at' => $payment === 'paid' ? Carbon::parse($paidAt) : null,
    ]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'service_price' => $price,
        'discount_amount' => 0,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function finExpense(string $spent, float|int $amount, ?string $paidOn = null, string $category = 'laundry'): Expense
{
    return Expense::factory()->create([
        'expense_date' => $spent,
        'amount' => $amount,
        'category' => $category,
        'payment_status' => $paidOn ? 'paid' : 'unpaid',
        'payment_date' => $paidOn,
    ]);
}

function finSalary(string $start, string $end, array $amounts = [], ?string $paidOn = null): SalaryRecord
{
    $record = SalaryRecord::factory()->forPeriod($start, $end)->create(array_merge(['basic_salary' => 5000], $amounts));

    if ($paidOn) {
        $record->forceFill(['payment_status' => 'paid', 'payment_date' => $paidOn, 'paid_by' => User::factory()->create()->id])->save();
    }

    return $record->fresh();
}

function finPage(string $from = '2026-11-01', string $to = '2026-11-30')
{
    return Livewire::actingAs(User::factory()->admin()->create())->test(SummaryPage::class, ['from' => $from, 'to' => $to]);
}

function finRange(string $from = '2026-11-01', string $to = '2026-11-30'): ReportRange
{
    return ReportRange::resolve('custom', $from, $to);
}

test('guests and front desk cannot use the financial summary', function () {
    Livewire::test(SummaryPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertForbidden();

    Livewire::actingAs(User::factory()->frontDesk()->create())
        ->test(SummaryPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertForbidden();
});

test('the period cannot be changed from the browser', function () {
    expect(fn () => finPage()->set('from', '2020-01-01'))->toThrow(Exception::class);
});

test('the balance is service income less paid expenses less paid salaries', function () {
    finIncome('2026-11-10 10:00', 120000);
    finExpense('2026-11-05', 31500, '2026-11-05');
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 45000], '2026-11-20');

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['income'] === 12000000 && $f['expenses'] === 3150000
            && $f['salaries'] === 4500000 && $f['balance'] === 4350000)
        ->assertSee('Service income')
        ->assertSee('Paid expenses')
        ->assertSee('Paid salaries')
        ->assertSee('Financial balance')
        ->assertSee('₱120,000.00')
        ->assertSee('₱31,500.00')
        ->assertSee('₱45,000.00')
        ->assertSee('₱43,500.00')
        ->assertSee('₱120,000.00 service income − ₱31,500.00 paid expenses − ₱45,000.00 paid salaries = ₱43,500.00.');
});

test('a negative balance is shown as a shortfall', function () {
    finIncome('2026-11-10 10:00', 1000);
    finExpense('2026-11-05', 3000, '2026-11-05');

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['balance'] === -200000)
        ->assertSee('− ₱2,000.00')
        ->assertSee('Shortfall: more paid out than received')
        ->assertDontSee('Cash received less cash paid out');
});

test('a positive balance is described as cash received less cash paid out', function () {
    finIncome('2026-11-10 10:00', 1000);

    finPage()->assertSee('Cash received less cash paid out')->assertDontSee('Shortfall');
});

test('service income includes only paid transactions, by the day they were paid', function () {
    finIncome('2026-10-31 23:59:59', 100);   // the day before
    finIncome('2026-11-01 00:00:00', 200);   // the first moment
    finIncome('2026-11-30 23:59:59', 400);   // the last moment
    finIncome('2026-12-01 00:00:00', 800);   // the day after
    finIncome('', 5000, 'Massage Services', 'unpaid');   // completed but not paid

    finPage()->assertViewHas('figures', fn ($f) => $f['income'] === 60000 && $f['income_count'] === 2);
});

test('only expenses paid within the period are deducted', function () {
    finExpense('2026-10-28', 900, '2026-11-02');    // spent in October, paid in November: counts
    finExpense('2026-11-10', 300, '2026-11-10');    // spent and paid in November: counts
    finExpense('2026-11-12', 5000);                  // spent in November, not paid: does not count
    finExpense('2026-11-20', 700, '2026-12-01');    // spent in November, paid in December: does not count
    finExpense('2026-10-30', 600, '2026-10-31');    // paid in October: does not count

    finPage()->assertViewHas('figures', fn ($f) => $f['expenses'] === 120000 && $f['expenses_count'] === 2);
});

test('only salaries paid within the period are deducted', function () {
    finSalary('2026-10-01', '2026-10-15', ['basic_salary' => 4000], '2026-11-02');    // paid in November: counts
    finSalary('2026-10-16', '2026-10-31', ['basic_salary' => 3000], '2026-10-31');    // paid in October: does not count
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 5500]);                    // unpaid: does not count
    finSalary('2026-11-16', '2026-11-30', ['basic_salary' => 2000], '2026-12-02');    // paid in December: does not count

    finPage()->assertViewHas('figures', fn ($f) => $f['salaries'] === 400000 && $f['salaries_count'] === 1);
});

test('unpaid expenses and salaries are never deducted but are listed for information', function () {
    finIncome('2026-11-10 10:00', 1000);
    finExpense('2026-11-12', 5000);
    finExpense('2026-11-15', 250);
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 4000]);
    finIncome('', 700, 'Massage Services', 'unpaid');

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['expenses'] === 0 && $f['salaries'] === 0 && $f['balance'] === 100000)
        ->assertSee('Not counted as cash in this period')
        ->assertSee('Unpaid expenses spent in this period')
        ->assertSee('₱5,250.00')
        ->assertSee('(2 expenses)')
        ->assertSee('Unpaid salary records with a pay period in these dates')
        ->assertSee('₱4,000.00')
        ->assertSee('(1 record)')
        ->assertSee('Completed work waiting for payment (as of now)')
        ->assertSee('₱700.00')
        ->assertSee('(1 transaction)');
});

test('marking an expense or salary as paid moves it into the balance', function () {
    $expense = finExpense('2026-11-12', 5000);
    $salary = finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 4000]);

    finPage()->assertViewHas('figures', fn ($f) => $f['expenses'] === 0 && $f['salaries'] === 0);

    $expense->update(['payment_status' => 'paid', 'payment_date' => '2026-11-20']);
    $salary->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-11-25', 'paid_by' => User::factory()->create()->id])->save();

    finPage()->assertViewHas('figures', fn ($f) => $f['expenses'] === 500000 && $f['salaries'] === 400000 && $f['balance'] === -900000);
});

test('commission is inside the salary and is never deducted a second time', function () {
    finIncome('2026-11-10 10:00', 1000);
    finSalary('2026-11-01', '2026-11-30', ['basic_salary' => 5000, 'total_commission' => 300, 'allowance' => 1500, 'deductions' => 200], '2026-12-05');
    $paidNovember = finSalary('2026-10-01', '2026-10-31', ['basic_salary' => 5000, 'total_commission' => 300, 'allowance' => 1500, 'deductions' => 200], '2026-11-20');

    expect($paidNovember->net_salary)->toBe('6600.00');

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['salaries'] === 660000
            && $f['salary_basic'] === 500000 && $f['salary_commission'] === 30000
            && $f['salary_allowance'] === 150000 && $f['salary_deductions'] === 20000
            // 1,000 income - 6,600 paid salaries. The 300 commission is not subtracted again.
            && $f['balance'] === 100000 - 660000)
        ->assertSee('Paid salaries breakdown')
        ->assertSee('Commission is part of the salary, so it is already included in the paid salaries above and is never deducted a second time.');
});

test('nothing is counted twice across adjacent periods', function () {
    $transactions = [['2026-11-30 23:59:59', 100], ['2026-12-01 00:00:00', 200], ['2026-11-15 12:00:00', 400]];

    foreach ($transactions as [$paidAt, $price]) {
        finIncome($paidAt, $price);
    }

    finExpense('2026-11-20', 50, '2026-11-30');
    finExpense('2026-11-25', 70, '2026-12-01');
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 3000], '2026-11-30');
    finSalary('2026-11-16', '2026-11-30', ['basic_salary' => 4000], '2026-12-01');

    $november = (new FinancialSummary(finRange('2026-11-01', '2026-11-30')))->figures();
    $december = (new FinancialSummary(finRange('2026-12-01', '2026-12-31')))->figures();
    $both = (new FinancialSummary(finRange('2026-11-01', '2026-12-31')))->figures();

    foreach (['income', 'expenses', 'salaries', 'balance'] as $key) {
        expect($november[$key] + $december[$key])->toBe($both[$key]);
    }

    expect($both['income'])->toBe(70000)->and($both['expenses'])->toBe(12000)->and($both['salaries'])->toBe(700000);
});

test('the same transaction, expense or salary record is never counted in two figures', function () {
    finIncome('2026-11-10 10:00', 1000);
    finExpense('2026-11-12', 300, '2026-11-12');
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 4000], '2026-11-20');

    $figures = (new FinancialSummary(finRange()))->figures();

    // Each figure comes from its own table, so the counts are exactly the rows that exist.
    expect($figures['income_count'])->toBe(ServiceTransaction::query()->paid()->count())
        ->and($figures['expenses_count'])->toBe(Expense::query()->paid()->count())
        ->and($figures['salaries_count'])->toBe(SalaryRecord::query()->paid()->count());
});

test('the balance matches the underlying records', function () {
    finIncome('2026-11-05 10:00', 500);
    finIncome('2026-11-12 10:00', 1200.5);
    finExpense('2026-11-06', 250.25, '2026-11-06');
    finExpense('2026-11-08', 99.99, '2026-11-09');
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 800, 'deductions' => '10.10'], '2026-11-16');

    $income = ServiceTransaction::query()->paidBetween('2026-11-01', '2026-11-30')->get()->sum(fn ($t) => (int) round((float) $t->net_amount * 100));
    $expenses = Expense::query()->paidBetween('2026-11-01', '2026-11-30')->get()->sum(fn ($e) => (int) round((float) $e->amount * 100));
    $salaries = SalaryRecord::query()->paid()->whereBetween('payment_date', ['2026-11-01', '2026-11-30'])->get()->sum(fn ($s) => (int) round((float) $s->net_salary * 100));

    expect($income)->toBe(170050)->and($expenses)->toBe(35024)->and($salaries)->toBe(78990);

    finPage()->assertViewHas('figures', fn ($f) => $f['income'] === $income
        && $f['expenses'] === $expenses
        && $f['salaries'] === $salaries
        && $f['balance'] === $income - $expenses - $salaries
        && $f['balance'] === 56036);
});

test('the summary agrees with the income expense and salary reports', function () {
    finIncome('2026-11-05 10:00', 500);
    finIncome('2026-11-12 10:00', 1200);
    finExpense('2026-11-06', 250, '2026-11-06');
    finExpense('2026-10-30', 400, '2026-11-03');
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 800], '2026-11-16');

    $range = finRange();
    $figures = (new FinancialSummary($range))->figures();

    expect($figures['income'])->toBe((new IncomeReport($range))->summary()['net'])
        ->and($figures['expenses'])->toBe((new ExpenseReport($range, 'payment'))->summary()['paid'])
        ->and($figures['salaries'])->toBe((new SalaryReport($range, 'payment'))->summary()['paid'])
        ->and($figures['expenses'])->toBe(Expense::sumCents(Expense::paidBetween('2026-11-01', '2026-11-30')));
});

test('the breakdowns add up to the headline figures', function () {
    finIncome('2026-11-05 10:00', 500, 'Massage Services');
    finIncome('2026-11-06 10:00', 250, 'Nail Care Services');
    finExpense('2026-11-06', 300, '2026-11-06', 'laundry');
    finExpense('2026-11-07', 6500, '2026-11-08', 'utilities');

    $page = finPage()
        ->assertSee('Income breakdown')
        ->assertSee('Paid expenses breakdown')
        ->assertSee('Massage Services')
        ->assertSee('Nail Care Services')
        ->assertSee('Utilities')
        ->assertSee('Laundry');

    $figures = $page->viewData('figures');

    expect($page->viewData('incomeByCategory')->sum('net'))->toBe($figures['income'])
        ->and($page->viewData('expensesByCategory')->sum('paid'))->toBe($figures['expenses']);
});

test('an empty period shows zeros and friendly messages', function () {
    finPage()
        ->assertViewHas('figures', fn ($f) => $f['income'] === 0 && $f['expenses'] === 0 && $f['salaries'] === 0 && $f['balance'] === 0)
        ->assertSee('₱0.00')
        ->assertSee('No paid transactions in this period.')
        ->assertSee('No expenses were paid in this period.')
        ->assertSee('No salaries were paid in this period.');
});

test('the summary says it is a cash view and not a profit statement', function () {
    finPage()
        ->assertSee('This is a cash summary, not a profit and loss statement.')
        ->assertSee('please do not read the balance as net profit')
        ->assertSee('Financial balance')
        ->assertDontSee('Net profit')
        ->assertSee('Unpaid items are not deducted.');
});

test('the caution about recent salaries shows only when the period includes today', function () {
    finPage('2026-12-01', '2026-12-31')
        ->assertSee('Salaries are prepared after a pay period ends, so for recent days the balance can look better than it will once those salaries are paid.');

    finPage('2026-11-01', '2026-11-30')
        ->assertDontSee('Salaries are prepared after a pay period ends');

    finPage('2026-12-12', '2026-12-12')->assertSee('Salaries are prepared after a pay period ends');
});

test('a period that is not valid shows a message instead of results', function () {
    finPage('2026-11-30', '2026-11-01')
        ->assertViewHas('figures', null)
        ->assertSee('Choose a valid period to see this report.')
        ->assertDontSee('Financial balance');
});

test('deleted expenses and salary records are never counted', function () {
    $this->actingAs(User::factory()->admin()->create());
    finExpense('2026-11-12', 5000)->deleteUnpaid();
    finSalary('2026-11-01', '2026-11-15', ['basic_salary' => 4000])->deleteUnpaid();

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['expenses'] === 0 && $f['salaries'] === 0)
        ->assertViewHas('notCounted', fn ($n) => $n['unpaid_expenses']['count'] === 0 && $n['unpaid_salaries']['count'] === 0);
});

test('a warning appears when the underlying figures do not reconcile', function () {
    $line = finIncome('2026-11-10 10:00', 500);

    finPage()->assertDontSee('do not add up to their underlying records');

    // Something changed the data directly, behind the application's back.
    DB::table('transaction_details')->where('id', $line->id)->update(['net_amount' => 1]);

    finPage()
        ->assertViewHas('figures', fn ($f) => $f['reconciles'] === false)
        ->assertSee('do not add up to their underlying records');
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    finIncome('2026-11-10 10:00', 1234567.5);

    finPage()->assertSee('₱1,234,567.50');
});

test('the class refuses an invalid period', function () {
    expect(fn () => new FinancialSummary(ReportRange::resolve('custom', '2026-11-30', '2026-11-01')))
        ->toThrow(InvalidArgumentException::class);
});

test('the reports page shows the summary for the selected period and tab', function () {
    $admin = User::factory()->admin()->create();
    finIncome('2026-12-03 10:00', 1000);
    finIncome('2026-11-10 10:00', 7000);

    $page = Livewire::actingAs($admin)->test(ReportsHome::class)
        ->set('report', 'summary')
        ->assertSee('Financial Summary Report')
        ->assertSee('₱1,000.00')
        ->assertDontSee('₱7,000.00');

    $page->call('setPreset', 'custom')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('₱7,000.00')
        ->assertDontSee('₱1,000.00');

    $this->actingAs($admin)->get('/reports?report=summary&preset=custom&from=2026-11-01&to=2026-11-30')
        ->assertOk()->assertSee('Financial balance')->assertSee('₱7,000.00');
});

test('the summary runs the same number of queries however much data is in the period', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/reports?report=summary&preset=custom&from=2026-11-01&to=2026-11-30')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        finIncome('2026-11-1'.$i.' 10:00', 100);
        finExpense('2026-11-0'.$i, 100, '2026-11-0'.$i);
    }

    finSalary('2026-11-01', '2026-11-15', [], '2026-11-16');

    $small = $countQueries();

    foreach (range(1, 8) as $i) {
        finIncome('2026-11-2'.$i.' 10:00', 100, 'Category '.$i);
        finExpense('2026-11-1'.$i, 100, '2026-11-1'.$i, 'utilities');
    }

    expect($countQueries())->toBe($small);
});