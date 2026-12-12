<?php

use App\Livewire\Reports\Expenses as ExpenseReportPage;
use App\Livewire\Reports\Index as ReportsHome;
use App\Models\Expense;
use App\Models\User;
use App\Support\ExpenseReport;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

function exrExpense(string $date, float|int|string $amount, string $category = 'laundry', ?string $paidOn = null, string $description = 'An expense'): Expense
{
    return Expense::factory()->create([
        'expense_date' => $date,
        'amount' => $amount,
        'category' => $category,
        'description' => $description,
        'payment_status' => $paidOn ? 'paid' : 'unpaid',
        'payment_date' => $paidOn,
    ]);
}

function exrPage(string $from = '2026-11-01', string $to = '2026-11-30', ?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())
        ->test(ExpenseReportPage::class, ['from' => $from, 'to' => $to]);
}

test('guests and front desk cannot use the expense report', function () {
    Livewire::test(ExpenseReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertForbidden();

    Livewire::actingAs(User::factory()->frontDesk()->create())
        ->test(ExpenseReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertForbidden();
});

test('the period cannot be changed from the browser', function () {
    expect(fn () => exrPage()->set('from', '2020-01-01'))->toThrow(Exception::class);
});

test('the report shows the total, paid and unpaid amounts with counts', function () {
    exrExpense('2026-11-05', 1200.5, 'laundry', '2026-11-05');
    exrExpense('2026-11-12', 6500, 'utilities');
    exrExpense('2026-11-20', 800, 'laundry', '2026-11-25');

    exrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 3 && $s['total'] === 850050
            && $s['paid'] === 200050 && $s['paid_count'] === 2
            && $s['unpaid'] === 650000 && $s['unpaid_count'] === 1)
        ->assertSee('Total recorded')
        ->assertSee('₱8,500.50')
        ->assertSee('₱2,000.50')
        ->assertSee('₱6,500.00')
        ->assertSee('3 expenses')
        ->assertSee('2 expenses')
        ->assertSee('1 expense');
});

test('the expense date is the default and counts both ends of the period', function () {
    exrExpense('2026-10-31', 100);
    exrExpense('2026-11-01', 200);
    exrExpense('2026-11-30', 400);
    exrExpense('2026-12-01', 800);

    exrPage()
        ->assertSet('basis', 'expense')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 2 && $s['total'] === 60000);

    exrPage('2026-11-30', '2026-11-30')->assertViewHas('summary', fn ($s) => $s['count'] === 1 && $s['total'] === 40000);
});

test('the payment date view counts only paid expenses, by when they were paid', function () {
    // Spent in October, paid in November.
    exrExpense('2026-10-28', 900, 'supplies', '2026-11-02', 'Paid late');
    // Spent and paid in November.
    exrExpense('2026-11-10', 300, 'laundry', '2026-11-10', 'Paid at once');
    // Spent in November, not paid yet.
    exrExpense('2026-11-12', 5000, 'utilities', null, 'Still owed');
    // Spent in October, paid in December.
    exrExpense('2026-10-30', 700, 'rent', '2026-12-01', 'Paid next month');

    exrPage()->call('setBasis', 'payment')
        ->assertSet('basis', 'payment')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 2 && $s['total'] === 120000 && $s['paid'] === 120000 && $s['unpaid'] === 0)
        ->assertSee('Paid late')
        ->assertSee('Paid at once')
        ->assertDontSee('Still owed')
        ->assertDontSee('Paid next month')
        ->assertSee('Paid in this period')
        ->assertSee('₱1,200.00');

    // The same expenses, counted by the day they were spent.
    exrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 2 && $s['total'] === 530000)
        ->assertSee('Paid at once')
        ->assertSee('Still owed')
        ->assertDontSee('Paid late');
});

test('the payment date view mentions what is still owed for the period', function () {
    exrExpense('2026-11-10', 300, 'laundry', '2026-11-10');
    exrExpense('2026-11-12', 5000, 'utilities');
    exrExpense('2026-11-15', 250, 'supplies');

    exrPage()->call('setBasis', 'payment')
        ->assertSee('Separately, ₱5,250.00 across 2 expenses spent in this period have not been paid yet.')
        ->assertSee('Unpaid expenses have no payment date, so they are not included here.');

    $this->actingAs(User::factory()->admin()->create());
    Expense::query()->unpaid()->get()->each->deleteUnpaid();

    exrPage()->call('setBasis', 'payment')->assertDontSee('Separately');
});

test('the screen says which date it is counting by', function () {
    exrExpense('2026-11-10', 300, 'laundry', '2026-11-10');

    exrPage()
        ->assertSee('Showing expenses by the day the money was spent')
        ->assertSee('Date based on')
        ->call('setBasis', 'payment')
        ->assertSee('Showing expenses paid within this period, by the day the money was handed over.')
        ->call('setBasis', 'expense')
        ->assertSee('Showing expenses by the day the money was spent');
});

test('an unknown date basis is ignored', function () {
    exrExpense('2026-11-10', 300);

    exrPage()->call('setBasis', 'nonsense')->assertSet('basis', 'expense');
});

test('category totals are accurate and add up to the summary', function () {
    exrExpense('2026-11-05', 1200.5, 'laundry', '2026-11-05');
    exrExpense('2026-11-06', 800, 'laundry');
    exrExpense('2026-11-12', 6500, 'utilities', '2026-11-13');
    exrExpense('2026-11-20', 250.25, 'repairs_maintenance');

    $page = exrPage()->assertViewHas('categories', fn ($rows) => $rows->map(fn ($r) => Arr::only($r, ['label', 'count', 'total', 'paid', 'unpaid']))->all() === [
        ['label' => 'Utilities', 'count' => 1, 'total' => 650000, 'paid' => 650000, 'unpaid' => 0],
        ['label' => 'Laundry', 'count' => 2, 'total' => 200050, 'paid' => 120050, 'unpaid' => 80000],
        ['label' => 'Repairs & Maintenance', 'count' => 1, 'total' => 25025, 'paid' => 0, 'unpaid' => 25025],
    ]);

    $summary = $page->viewData('summary');
    $categories = $page->viewData('categories');

    expect($categories->sum('total'))->toBe($summary['total'])
        ->and($categories->sum('paid'))->toBe($summary['paid'])
        ->and($categories->sum('unpaid'))->toBe($summary['unpaid'])
        ->and($categories->sum('count'))->toBe($summary['count']);

    $page->assertSee('By category')->assertSee('Utilities')->assertSee('Repairs & Maintenance')->assertSee('Total');
});

test('categories with no expenses in the period are not listed', function () {
    exrExpense('2026-11-05', 100, 'laundry');
    exrExpense('2026-10-05', 999, 'rent');

    exrPage()
        ->assertViewHas('categories', fn ($rows) => $rows->count() === 1)
        ->assertDontSee('Rent');
});

test('the records show description, dates, amount, status and payment date', function () {
    exrExpense('2026-11-05', 1200.5, 'laundry', '2026-11-08', 'Monthly laundry');
    exrExpense('2026-11-12', 6500, 'utilities', null, 'Electricity bill');

    exrPage()
        ->assertSee('Expense records')
        ->assertSee('EXP-0001')
        ->assertSee(route('expenses.show', Expense::first()), false)
        ->assertSee('Monthly laundry')
        ->assertSee('Nov 5, 2026')
        ->assertSee('Laundry')
        ->assertSee('₱1,200.50')
        ->assertSee('Paid')
        ->assertSee('Nov 8, 2026')
        ->assertSee('Electricity bill')
        ->assertSee('Unpaid')
        ->assertSee('Payment date');
});

test('paid and unpaid expenses are told apart and unpaid ones never show a payment date', function () {
    exrExpense('2026-11-05', 100, 'laundry', '2026-11-08', 'Settled expense');
    exrExpense('2026-11-06', 200, 'laundry', null, 'Owed expense');

    $page = exrPage();
    $records = $page->viewData('records');

    expect($records->firstWhere('description', 'Settled expense')->payment_status->value)->toBe('paid')
        ->and($records->firstWhere('description', 'Settled expense')->payment_date)->not->toBeNull()
        ->and($records->firstWhere('description', 'Owed expense')->payment_status->value)->toBe('unpaid')
        ->and($records->firstWhere('description', 'Owed expense')->payment_date)->toBeNull();

    // Unpaid money is never counted as paid.
    expect($page->viewData('summary')['paid'])->toBe(10000)
        ->and($page->viewData('summary')['unpaid'])->toBe(20000);
});

test('the paid and unpaid filter separates the records', function () {
    exrExpense('2026-11-05', 100, 'laundry', '2026-11-08', 'Settled expense');
    exrExpense('2026-11-06', 200, 'laundry', null, 'Owed expense');

    exrPage()->call('setStatus', 'paid')->assertSet('status', 'paid')->assertSee('Settled expense')->assertDontSee('Owed expense')
        ->call('setStatus', 'unpaid')->assertSee('Owed expense')->assertDontSee('Settled expense')
        ->call('setStatus', 'all')->assertSee('Settled expense')->assertSee('Owed expense')
        ->call('setStatus', 'nonsense')->assertSet('status', 'all');
});

test('the filter does not change the summary or the category totals', function () {
    exrExpense('2026-11-05', 100, 'laundry', '2026-11-08');
    exrExpense('2026-11-06', 200, 'laundry');

    exrPage()->call('setStatus', 'paid')
        ->assertViewHas('summary', fn ($s) => $s['total'] === 30000 && $s['paid'] === 10000 && $s['unpaid'] === 20000);
});

test('the status filter is hidden in the payment date view because everything is paid', function () {
    exrExpense('2026-11-05', 100, 'laundry', '2026-11-08');

    exrPage()->assertSee('Unpaid')->call('setBasis', 'payment')->call('setStatus', 'unpaid')
        ->assertViewHas('records', fn ($rows) => $rows->total() === 1);

    exrPage()->call('setStatus', 'paid')->call('setBasis', 'payment')->assertSet('status', 'all');
});

test('the records are newest first by the date the report counts by', function () {
    exrExpense('2026-11-05', 100, 'laundry', '2026-11-28', 'Spent first, paid last');
    exrExpense('2026-11-20', 100, 'laundry', '2026-11-21', 'Spent last, paid first');

    exrPage()->assertSeeInOrder(['Spent last, paid first', 'Spent first, paid last']);
    exrPage()->call('setBasis', 'payment')->assertSeeInOrder(['Spent first, paid last', 'Spent last, paid first']);
});

test('the records are paginated fifteen per page and totals cover all of them', function () {
    foreach (range(1, 16) as $day) {
        exrExpense(Carbon::parse('2026-11-01')->addDays($day - 1)->format('Y-m-d'), 100, 'laundry', null, "Expense number {$day}");
    }

    exrPage()
        ->assertSee('Expense number 16')
        ->assertDontSee('Expense number 1 ')
        ->assertViewHas('summary', fn ($s) => $s['count'] === 16 && $s['total'] === 160000)
        ->call('gotoPage', 2)
        ->assertSee('EXP-0001');
});

test('an empty period shows a friendly message and zeros', function () {
    exrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 0 && $s['total'] === 0)
        ->assertSee('No expenses in this period')
        ->assertSee('₱0.00')
        ->assertDontSee('By category');

    exrPage()->call('setBasis', 'payment')->assertSee('No expenses were paid within these dates.');
});

test('a period that is not valid shows a message instead of results', function () {
    exrPage('2026-11-30', '2026-11-01')->assertViewHas('summary', null)->assertSee('Choose a valid period to see this report.');
});

test('deleted expenses never appear or count', function () {
    $this->actingAs(User::factory()->admin()->create());
    exrExpense('2026-11-05', 1000, 'laundry', null, 'Kept expense');
    exrExpense('2026-11-06', 400, 'laundry', null, 'Mistaken entry')->deleteUnpaid();

    exrPage()
        ->assertViewHas('summary', fn ($s) => $s['count'] === 1 && $s['total'] === 100000)
        ->assertSee('Kept expense')
        ->assertDontSee('Mistaken entry');
});

test('the report always covers every expense, whoever recorded it', function () {
    $deskA = User::factory()->frontDesk()->create();
    $deskB = User::factory()->frontDesk()->create();
    Expense::factory()->create(['expense_date' => '2026-11-05', 'amount' => 100, 'recorded_by' => $deskA->id, 'description' => 'By desk A']);
    Expense::factory()->create(['expense_date' => '2026-11-06', 'amount' => 200, 'recorded_by' => $deskB->id, 'description' => 'By desk B']);

    exrPage()->assertSee('By desk A')->assertSee('By desk B')->assertViewHas('summary', fn ($s) => $s['total'] === 30000);
});

test('the totals match the underlying expense records', function () {
    $rows = [
        ['2026-11-01', 1200.5, 'laundry', '2026-11-05'],
        ['2026-11-03', 33.35, 'supplies', null],
        ['2026-11-05', 6500, 'utilities', '2026-11-13'],
        ['2026-11-07', 0.10, 'other', null],
        ['2026-11-09', 0.20, 'other', null],
    ];

    foreach ($rows as [$date, $amount, $category, $paidOn]) {
        exrExpense($date, $amount, $category, $paidOn);
    }

    $all = Expense::query()->spentBetween('2026-11-01', '2026-11-30')->get();

    $page = exrPage();
    $summary = $page->viewData('summary');

    expect($summary['count'])->toBe(5)
        ->and($summary['total'])->toBe($all->sum(fn ($e) => Money::cents($e->amount)))
        ->and($summary['paid'])->toBe($all->where('payment_status.value', 'paid')->sum(fn ($e) => Money::cents($e->amount)))
        ->and($summary['unpaid'])->toBe($all->where('payment_status.value', 'unpaid')->sum(fn ($e) => Money::cents($e->amount)))
        ->and($summary['total'])->toBe(773415)
        ->and($summary['paid'])->toBe(770050)
        ->and($summary['unpaid'])->toBe(3365);

    // And it agrees with the reporting helpers on the model.
    expect($summary['total'])->toBe(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))
        ->and($summary['paid'])->toBe(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')->paid()));
});

test('the payment date totals match the paid between helper', function () {
    exrExpense('2026-10-28', 900, 'supplies', '2026-11-02');
    exrExpense('2026-11-10', 300, 'laundry', '2026-11-10');
    exrExpense('2026-11-12', 5000, 'utilities');

    $page = exrPage()->call('setBasis', 'payment');

    expect($page->viewData('summary')['paid'])->toBe(Expense::sumCents(Expense::paidBetween('2026-11-01', '2026-11-30')))
        ->and($page->viewData('summary')['paid'])->toBe(120000);
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    exrExpense('2026-11-05', 1234567.5, 'rent');

    exrPage()->assertSee('₱1,234,567.50');
});

test('html in descriptions is escaped', function () {
    exrExpense('2026-11-05', 100, 'laundry', null, '<script>alert(1)</script>');

    exrPage()->assertDontSee('<script>alert(1)</script>', false);
});

test('the report class refuses an invalid period', function () {
    expect(fn () => new ExpenseReport(\App\Support\ReportRange::resolve('custom', '2026-11-30', '2026-11-01')))
        ->toThrow(InvalidArgumentException::class);
});

test('the reports page shows the expense report for the selected period and tab', function () {
    $admin = User::factory()->admin()->create();
    exrExpense('2026-12-03', 500, 'laundry', null, 'This month expense');
    exrExpense('2026-11-10', 900, 'laundry', null, 'Last month expense');

    $page = Livewire::actingAs($admin)->test(ReportsHome::class)
        ->set('report', 'expenses')
        ->assertSee('Expense Report')
        ->assertSee('This month expense')
        ->assertDontSee('Last month expense');

    $page->call('setPreset', 'custom')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Last month expense')
        ->assertDontSee('This month expense');

    $this->actingAs($admin)->get('/reports?report=expenses&preset=custom&from=2026-11-01&to=2026-11-30')
        ->assertOk()->assertSee('Last month expense');
});

test('the expense report runs the same number of queries however many expenses are in the period', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/reports?report=expenses&preset=custom&from=2026-11-01&to=2026-11-30')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        exrExpense('2026-11-0'.$i, 100, 'laundry');
    }

    $small = $countQueries();

    foreach (range(1, 12) as $i) {
        exrExpense('2026-11-'.str_pad((string) (10 + $i), 2, '0', STR_PAD_LEFT), 100, 'utilities', '2026-11-30');
    }

    expect($countQueries())->toBe($small);
});