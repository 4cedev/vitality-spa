<?php

use App\Enums\ServiceStatus;
use App\Livewire\Expenses\Create as RptAddExpense;
use App\Livewire\Reports\Expenses as RptExpensesTab;
use App\Livewire\Reports\Income as RptIncomeTab;
use App\Livewire\Reports\Index as RptReportsPage;
use App\Livewire\Reports\Salary as RptSalaryTab;
use App\Livewire\Reports\Summary as RptSummaryTab;
use App\Livewire\Salaries\Create as RptPrepareSalary;
use App\Livewire\Salaries\Payment as RptSalaryPayment;
use App\Livewire\Transactions\Payment as RptTransactionPayment;
use App\Livewire\Transactions\ServiceLines as RptServiceLines;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\FinancialSummary;
use App\Support\Money;
use App\Support\ReportRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock (a Monday) to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-14 12:00:00'));
});

function rptTab(string $component, string $from, string $to, ?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())
        ->test($component, ['from' => $from, 'to' => $to]);
}

// One customer visit, run through the real screens: services added, an employee assigned,
// a discount given, each service started and completed (or cancelled), then the transaction paid.
function rptVisit(User $user, Employee $employee, array $prices, ?string $paidAt, array $discounts = [], array $cancel = []): ServiceTransaction
{
    $moment = Carbon::parse($paidAt ?? '2026-12-02 09:00:00');
    test()->travelTo($moment->copy()->subHour());

    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    $lines = Livewire::actingAs($user)->test(RptServiceLines::class, ['transaction' => $transaction]);

    foreach ($prices as $index => $price) {
        $service = Service::factory()->create(['price' => $price, 'duration' => 60]);
        $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');

        $detail = $transaction->details()->orderBy('id')->get()->last();

        if (in_array($index, $cancel, true)) {
            $lines->call('changeStatus', $detail->id, 'cancelled');

            continue;
        }

        $lines->call('assignEmployee', $detail->id, (string) $employee->id);

        if (isset($discounts[$index])) {
            $lines->call('setDiscount', $detail->id, (string) $discounts[$index]);
        }

        $lines->call('changeStatus', $detail->id, 'in_progress');
        $lines->call('changeStatus', $detail->id, 'completed');
    }

    if ($paidAt !== null) {
        test()->travelTo($moment);

        $transaction = $transaction->fresh();

        Livewire::actingAs($user)->test(RptTransactionPayment::class, ['transaction' => $transaction])
            ->call('markPaid', $transaction->net_amount)
            ->assertHasNoErrors();
    }

    return $transaction->fresh();
}

// A paid transaction with one completed service, made directly with factories.
function rptPaidTransaction(string $paidAt, float|int $price, ?Employee $employee = null): ServiceTransaction
{
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse($paidAt)]);

    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['price' => $price])->id,
        'assigned_employee_id' => ($employee ?? Employee::factory()->create())->id,
        'service_price' => $price,
        'discount_amount' => 0,
        'service_status' => ServiceStatus::Completed,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $transaction->fresh();
}

function rptSnapshot(): array
{
    return collect(['service_transactions', 'transaction_details', 'expenses', 'salary_records', 'employees', 'services', 'users'])
        ->mapWithKeys(fn ($table) => [$table => [DB::table($table)->count(), DB::table($table)->max('updated_at')]])
        ->all();
}

function rptAdd(array $a, array $b): array
{
    foreach ($b as $key => $value) {
        $a[$key] = ($a[$key] ?? 0) + $value;
    }

    return $a;
}

// Paid transactions with two completed lines each, inserted straight into the tables with
// consistent amounts. Returns what the reports should show for them.
function rptBulkTransactions(int $from, int $to, array $serviceIds, array $employeeIds, int $userId): array
{
    $totals = ['transactions' => 0, 'gross' => 0, 'discount' => 0, 'net' => 0, 'performed' => 0, 'commission' => 0];

    for ($i = $from; $i <= $to; $i++) {
        $paidAt = Carbon::parse('2026-11-01 10:00:00')->addDays($i % 30);
        $stamp = $paidAt->format('Y-m-d H:i:s');
        $started = $paidAt->copy()->subHour()->format('Y-m-d H:i:s');

        $prices = [10000 + ($i % 7) * 2500, 5000 + ($i % 5) * 1000];
        $discounts = [$i % 2 === 0 ? 0 : 1000, 0];
        $gross = array_sum($prices);
        $discount = array_sum($discounts);
        $net = $gross - $discount;

        $transactionId = DB::table('service_transactions')->insertGetId([
            'transaction_id' => 'ST-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'transacted_at' => $started,
            'transaction_type' => 'walk_in',
            'primary_customer_name' => "Bulk customer {$i}",
            'number_of_customers' => 1,
            'service_location' => 'on_site',
            'total_amount' => Money::format($gross),
            'discount_amount' => Money::format($discount),
            'net_amount' => Money::format($net),
            'payment_status' => 'paid',
            'paid_at' => $stamp,
            'created_by' => $userId,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ]);

        foreach ([0, 1] as $j) {
            $lineNet = $prices[$j] - $discounts[$j];
            $commission = intdiv($lineNet * 30 + 50, 100);

            DB::table('transaction_details')->insert([
                'service_transaction_id' => $transactionId,
                'service_id' => $serviceIds[($i + $j) % count($serviceIds)],
                'assigned_employee_id' => $employeeIds[($i + $j) % count($employeeIds)],
                'duration' => 60,
                'service_price' => Money::format($prices[$j]),
                'discount_amount' => Money::format($discounts[$j]),
                'net_amount' => Money::format($lineNet),
                'commission' => Money::format($commission),
                'service_status' => 'completed',
                'started_at' => $started,
                'ended_at' => $stamp,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);

            $totals['performed']++;
            $totals['commission'] += $commission;
        }

        $totals['transactions']++;
        $totals['gross'] += $gross;
        $totals['discount'] += $discount;
        $totals['net'] += $net;
    }

    return $totals;
}

function rptBulkExpenses(int $from, int $to, int $userId): array
{
    $totals = ['count' => 0, 'total' => 0, 'paid_count' => 0, 'paid' => 0, 'unpaid_count' => 0, 'unpaid' => 0];
    $categories = ['laundry', 'utilities', 'supplies', 'rent'];

    for ($i = $from; $i <= $to; $i++) {
        $date = Carbon::parse('2026-11-01')->addDays($i % 28)->format('Y-m-d');
        $cents = 5000 + $i * 37;
        $paid = $i % 3 === 0;

        DB::table('expenses')->insert([
            'expense_id' => 'EXP-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'expense_date' => $date,
            'description' => "Bulk expense {$i}",
            'category' => $categories[$i % 4],
            'amount' => Money::format($cents),
            'payment_status' => $paid ? 'paid' : 'unpaid',
            'payment_date' => $paid ? $date : null,
            'recorded_by' => $userId,
            'created_at' => $date.' 09:00:00',
            'updated_at' => $date.' 09:00:00',
        ]);

        $totals['count']++;
        $totals['total'] += $cents;
        $totals[$paid ? 'paid_count' : 'unpaid_count']++;
        $totals[$paid ? 'paid' : 'unpaid'] += $cents;
    }

    return $totals;
}

function rptBulkSalaries(int $from, int $to, array $employeeIds, int $userId): array
{
    $totals = [
        'count' => 0, 'basic' => 0, 'commission' => 0, 'allowance' => 0, 'deductions' => 0, 'net' => 0,
        'paid_count' => 0, 'paid' => 0, 'unpaid_count' => 0, 'unpaid' => 0,
    ];

    for ($k = $from; $k <= $to; $k++) {
        $basic = (1000 + $k) * 100;
        $allowance = 5000;
        $deductions = $k % 2 === 0 ? 2000 : 0;
        $net = $basic + $allowance - $deductions;
        $paid = $k % 2 === 0;

        DB::table('salary_records')->insert([
            'salary_id' => 'SAL-'.str_pad((string) $k, 4, '0', STR_PAD_LEFT),
            'employee_id' => $employeeIds[($k - 1) % count($employeeIds)],
            'pay_period_start' => $paid ? '2026-11-01' : '2026-11-16',
            'pay_period_end' => $paid ? '2026-11-15' : '2026-11-30',
            'basic_salary' => Money::format($basic),
            'total_commission' => '0.00',
            'allowance' => Money::format($allowance),
            'deductions' => Money::format($deductions),
            'net_salary' => Money::format($net),
            'payment_status' => $paid ? 'paid' : 'unpaid',
            'payment_date' => $paid ? '2026-11-30' : null,
            'prepared_by' => $userId,
            'paid_by' => $paid ? $userId : null,
            'created_at' => '2026-12-01 09:00:00',
            'updated_at' => '2026-12-01 09:00:00',
        ]);

        $totals['count']++;
        $totals['basic'] += $basic;
        $totals['allowance'] += $allowance;
        $totals['deductions'] += $deductions;
        $totals['net'] += $net;
        $totals[$paid ? 'paid_count' : 'unpaid_count']++;
        $totals[$paid ? 'paid' : 'unpaid'] += $net;
    }

    return $totals;
}

test('a full month runs through the real screens and every report agrees', function () {
    $admin = User::factory()->admin()->create(['name' => 'Owner']);
    $desk = User::factory()->frontDesk()->create(['name' => 'Front Desk']);
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);

    // 1. Customers are served and pay at the front desk.
    rptVisit($desk, $maria, [500, 350], '2026-11-05 10:00', [0 => 50]);    // ST-0001: net 800 (a discount on one service)
    rptVisit($desk, $ana, [1000], '2026-11-12 14:00');                      // ST-0002: net 1,000
    rptVisit($desk, $ana, [300, 200], '2026-11-20 11:00', [], [1]);         // ST-0003: net 300 (one service cancelled)
    rptVisit($desk, $maria, [400], '2026-11-30 23:30');                     // ST-0004: net 400, paid on the last evening of November
    rptVisit($desk, $maria, [800], '2026-12-01 00:10');                     // ST-0005: net 800, paid just after midnight in December
    rptVisit($desk, $ana, [600], null);                                      // ST-0006: completed but never paid

    // 2. Expenses are recorded at the front desk (spent and paid on different days).
    test()->travelTo(Carbon::parse('2026-12-14 12:00:00'));

    foreach ([
        ['2026-10-28', 'supplies', 'Bought in October and paid in November', 900, '2026-11-02'],
        ['2026-11-10', 'laundry', 'Laundry paid at once', 300, '2026-11-10'],
        ['2026-11-12', 'utilities', 'Electricity bill still owed', 5000, null],
        ['2026-11-20', 'rent', 'November rent paid in December', 700, '2026-12-01'],
    ] as [$spent, $category, $description, $amount, $paidOn]) {
        $form = Livewire::actingAs($desk)->test(RptAddExpense::class)
            ->set('expense_date', $spent)
            ->set('category', $category)
            ->set('description', $description)
            ->set('amount', (string) $amount)
            ->set('payment_status', $paidOn ? 'paid' : 'unpaid');

        if ($paidOn) {
            $form->set('payment_date', $paidOn);
        }

        $form->call('save')->assertHasNoErrors();
    }

    // 3. The owner prepares the salaries and pays two of them.
    $prepare = function (Employee $employee, string $start, string $end, string $basic, string $deductions = '', string $rate = '', string $days = '') use ($admin) {
        Livewire::actingAs($admin)->test(RptPrepareSalary::class)
            ->set('employee_id', (string) $employee->id)
            ->set('pay_period_start', $start)
            ->set('pay_period_end', $end)
            ->set('basic_salary', $basic)
            ->set('deductions', $deductions)
            ->set('daily_allowance', $rate)
            ->set('allowance_days', $days)
            ->call('save')
            ->assertHasNoErrors();

        return SalaryRecord::query()->latest('id')->first();
    };

    $pay = fn (SalaryRecord $record, string $date) => Livewire::actingAs($admin)
        ->test(RptSalaryPayment::class, ['record' => $record->fresh()])
        ->set('payment_date', $date)
        ->call('markPaid')
        ->assertHasNoErrors();

    $mariaOctober = $prepare($maria, '2026-10-01', '2026-10-31', '1000');                       // SAL-0001: no commission yet
    $mariaNovember = $prepare($maria, '2026-11-01', '2026-11-30', '5000', '200', '150', '10');  // SAL-0002
    $anaNovember = $prepare($ana, '2026-11-01', '2026-11-30', '4000');                          // SAL-0003

    $pay($mariaOctober, '2026-11-06');
    $pay($mariaNovember, '2026-12-05');

    // Maria's November commission is 30% of 450 + 350 + 400, and Ana's is 30% of 1,000 + 300.
    expect($mariaOctober->fresh()->net_salary)->toBe('1000.00')
        ->and($mariaNovember->fresh()->total_commission)->toBe('360.00')
        ->and($mariaNovember->fresh()->net_salary)->toBe('6660.00')
        ->and($anaNovember->fresh()->total_commission)->toBe('390.00')
        ->and($anaNovember->fresh()->net_salary)->toBe('4390.00');

    // 4. November, report by report.
    $income = rptTab(RptIncomeTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($income->viewData('summary'))->toMatchArray([
        'transactions' => 4, 'gross' => 255000, 'discount' => 5000, 'net' => 250000,
        'performed' => 5, 'commission' => 75000, 'reconciles' => true,
    ]);
    expect($income->viewData('employees')->pluck('net', 'name')->all())->toBe(['Ana Reyes' => 130000, 'Maria Santos' => 120000]);
    expect($income->viewData('employees')->pluck('commission', 'name')->all())->toBe(['Ana Reyes' => 39000, 'Maria Santos' => 36000]);
    expect($income->viewData('awaiting'))->toMatchArray(['transactions' => 1, 'net' => 60000]);

    $expenses = rptTab(RptExpensesTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($expenses->viewData('summary'))->toMatchArray([
        'count' => 3, 'total' => 600000, 'paid_count' => 2, 'paid' => 100000, 'unpaid_count' => 1, 'unpaid' => 500000,
    ]);

    $expenses->call('setBasis', 'payment');

    expect($expenses->viewData('summary'))->toMatchArray(['count' => 2, 'total' => 120000, 'paid' => 120000, 'unpaid_count' => 0, 'unpaid' => 0])
        ->and($expenses->viewData('owed'))->toMatchArray(['count' => 1, 'cents' => 500000]);

    $salary = rptTab(RptSalaryTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($salary->viewData('summary'))->toMatchArray([
        'count' => 2, 'basic' => 900000, 'commission' => 75000, 'allowance' => 150000, 'deductions' => 20000, 'net' => 1105000,
        'paid_count' => 1, 'paid' => 666000, 'unpaid_count' => 1, 'unpaid' => 439000, 'reconciles' => true,
    ]);

    $salary->call('setBasis', 'payment');

    expect($salary->viewData('summary'))->toMatchArray(['count' => 1, 'net' => 100000, 'paid' => 100000, 'unpaid' => 0]);

    $summary = rptTab(RptSummaryTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($summary->viewData('figures'))->toMatchArray([
        'income' => 250000, 'income_count' => 4, 'expenses' => 120000, 'expenses_count' => 2,
        'salaries' => 100000, 'salaries_count' => 1, 'balance' => 30000, 'reconciles' => true,
    ]);
    expect($summary->viewData('notCounted'))->toMatchArray([
        'unpaid_expenses' => ['count' => 1, 'cents' => 500000],
        'unpaid_salaries' => ['count' => 1, 'cents' => 439000],
        'awaiting_payment' => ['count' => 1, 'cents' => 60000],
    ]);

    // 5. December: the items paid after midnight land here, and nowhere in November.
    $december = (new FinancialSummary(ReportRange::resolve('custom', '2026-12-01', '2026-12-31')))->figures();

    expect($december)->toMatchArray(['income' => 80000, 'expenses' => 70000, 'salaries' => 666000, 'balance' => -656000]);

    // 6. Nothing is counted twice: November and December add up to the two months together.
    $both = (new FinancialSummary(ReportRange::resolve('custom', '2026-11-01', '2026-12-31')))->figures();

    expect($both)->toMatchArray(['income' => 330000, 'expenses' => 190000, 'salaries' => 766000, 'balance' => -626000]);

    foreach (['income', 'expenses', 'salaries', 'balance'] as $key) {
        expect($summary->viewData('figures')[$key] + $december[$key])->toBe($both[$key]);
    }

    // 7. The Reports page shows the same figures, with one period shared by every tab.
    $page = Livewire::actingAs($admin)->test(RptReportsPage::class)
        ->call('setPreset', 'custom')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-30');

    foreach (['income', 'expenses', 'salary', 'summary'] as $tab) {
        $page->set('report', $tab)->assertSee('Showing Nov 1, 2026 to Nov 30, 2026 (30 days)');
    }

    $page->set('report', 'income')->assertSee('Net service income')->assertSee('₱2,550.00')->assertSee('₱50.00')->assertSee('₱2,500.00')->assertSee('₱750.00');
    $page->set('report', 'expenses')->assertSee('Total recorded')->assertSee('₱6,000.00')->assertSee('₱1,000.00')->assertSee('₱5,000.00');
    $page->set('report', 'salary')->assertSee('Total net salary')->assertSee('₱11,050.00')->assertSee('₱6,660.00')->assertSee('₱4,390.00');
    $page->set('report', 'summary')->assertSee('Financial balance')->assertSee('₱2,500.00')->assertSee('₱1,200.00')->assertSee('₱1,000.00')->assertSee('₱300.00')->assertSee('Cash received less cash paid out');

    $page->call('setPreset', 'custom')->set('dateFrom', '2026-12-01')->set('dateTo', '2026-12-31')
        ->assertSee('Shortfall: more paid out than received')
        ->assertSee('₱6,560.00')
        ->assertSee('Salaries are prepared after a pay period ends');

    // 8. The independent verification agrees, and so do the other modules' own checks.
    $this->artisan('reports:verify', ['--from' => '2026-11-01', '--to' => '2026-11-30'])->assertSuccessful();
    $this->artisan('reports:verify', ['--from' => '2026-12-01', '--to' => '2026-12-31'])->assertSuccessful();
    $this->artisan('reports:verify')->assertSuccessful();
    $this->artisan('salary:verify')->assertSuccessful();
    $this->artisan('expenses:verify')->assertSuccessful();
    $this->artisan('timer:verify')->assertSuccessful();
});

test('every report is for the administrator only', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();

    $urls = [
        '/reports',
        '/reports?report=income',
        '/reports?report=expenses',
        '/reports?report=salary',
        '/reports?report=summary',
        '/reports?report=salary&preset=custom&from=2026-11-01&to=2026-11-30',
    ];

    $args = ['from' => '2026-11-01', 'to' => '2026-11-30'];
    $tabs = [RptIncomeTab::class, RptExpensesTab::class, RptSalaryTab::class, RptSummaryTab::class];

    // Guests first, before anyone is signed in.
    foreach ($urls as $url) {
        $this->get($url)->assertRedirect('/login');
    }

    foreach ($tabs as $component) {
        Livewire::test($component, $args)->assertForbidden();
    }

    Livewire::test(RptReportsPage::class)->assertForbidden();

    // Then Front Desk.
    foreach ($urls as $url) {
        $this->actingAs($desk)->get($url)->assertForbidden();
    }

    foreach ($tabs as $component) {
        Livewire::actingAs($desk)->test($component, $args)->assertForbidden();
    }

    Livewire::actingAs($desk)->test(RptReportsPage::class)->assertForbidden();

    // Then the Administrator.
    foreach ($urls as $url) {
        $this->actingAs($admin)->get($url)->assertOk();
    }

    foreach ($tabs as $component) {
        Livewire::actingAs($admin)->test($component, $args)->assertOk();
    }

    Livewire::actingAs($admin)->test(RptReportsPage::class)->assertOk();

    $this->actingAs($desk)->get('/dashboard')->assertDontSee(route('reports.index'), false);
    $this->actingAs($admin)->get('/dashboard')->assertSee(route('reports.index'), false);
});

test('the shared date filter works the same on every report', function () {
    $admin = User::factory()->admin()->create();

    $headings = ['income' => 'Net service income', 'expenses' => 'Total recorded', 'salary' => 'Total net salary', 'summary' => 'Financial balance'];
    $periods = [
        'today' => 'Showing Dec 14, 2026 (1 day)',
        'this_week' => 'Showing Dec 14, 2026 to Dec 20, 2026 (7 days)',
        'this_month' => 'Showing Dec 1, 2026 to Dec 31, 2026 (31 days)',
    ];

    foreach ($headings as $tab => $heading) {
        foreach ($periods as $preset => $text) {
            // Opening the page with the preset renders the report for that period.
            Livewire::withQueryParams(['report' => $tab, 'preset' => $preset])
                ->actingAs($admin)
                ->test(RptReportsPage::class)
                ->assertSee($text)
                ->assertSee($heading);

            // Choosing the same preset on the page shows the same period.
            Livewire::actingAs($admin)->test(RptReportsPage::class)
                ->set('report', $tab)
                ->call('setPreset', $preset)
                ->assertSee($text);
        }

        // A custom range, opened from the address and chosen on the page.
        Livewire::withQueryParams(['report' => $tab, 'preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30'])
            ->actingAs($admin)
            ->test(RptReportsPage::class)
            ->assertSee('Showing Nov 1, 2026 to Nov 30, 2026 (30 days)')
            ->assertSee($heading);

        Livewire::actingAs($admin)->test(RptReportsPage::class)
            ->set('report', $tab)
            ->call('setPreset', 'custom')
            ->set('dateFrom', '2026-11-01')
            ->set('dateTo', '2026-11-30')
            ->assertSee('Showing Nov 1, 2026 to Nov 30, 2026 (30 days)');
    }
});

test('an invalid period hides every report and explains why', function () {
    $admin = User::factory()->admin()->create();

    foreach (['income' => 'Net service income', 'expenses' => 'Total recorded', 'salary' => 'Total net salary', 'summary' => 'Financial balance'] as $tab => $heading) {
        Livewire::actingAs($admin)->test(RptReportsPage::class)
            ->set('report', $tab)
            ->call('setPreset', 'custom')
            ->set('dateFrom', '2026-12-20')
            ->set('dateTo', '2026-12-10')
            ->assertSee('The start date cannot be after the end date.')
            ->assertDontSee($heading);

        Livewire::actingAs($admin)->test(RptReportsPage::class)
            ->set('report', $tab)
            ->call('setPreset', 'custom')
            ->set('dateFrom', '')
            ->assertSee('Choose both a start date and an end date.')
            ->assertDontSee($heading);
    }
});

test('the last moment of a day and the first moment of the next fall in exactly one period', function () {
    rptPaidTransaction('2026-11-30 23:59:59', 100);
    rptPaidTransaction('2026-12-01 00:00:00', 200);

    Expense::factory()->create(['expense_date' => '2026-11-30', 'amount' => 300, 'payment_status' => 'paid', 'payment_date' => '2026-11-30']);
    Expense::factory()->create(['expense_date' => '2026-12-01', 'amount' => 400, 'payment_status' => 'paid', 'payment_date' => '2026-12-01']);

    SalaryRecord::factory()->paid()->forPeriod('2026-11-16', '2026-11-30')->create(['basic_salary' => 500, 'payment_date' => '2026-11-30']);
    SalaryRecord::factory()->paid()->forPeriod('2026-12-01', '2026-12-05')->create(['basic_salary' => 600, 'payment_date' => '2026-12-01']);

    $admin = User::factory()->admin()->create();

    foreach ([
        // [day, income, expenses, salaries]
        ['2026-11-30', 10000, 30000, 50000],
        ['2026-12-01', 20000, 40000, 60000],
    ] as [$day, $income, $expenses, $salaries]) {
        expect(rptTab(RptIncomeTab::class, $day, $day, $admin)->viewData('summary'))->toMatchArray(['transactions' => 1, 'net' => $income]);

        $expenseTab = rptTab(RptExpensesTab::class, $day, $day, $admin);

        expect($expenseTab->viewData('summary'))->toMatchArray(['count' => 1, 'total' => $expenses]);

        expect($expenseTab->call('setBasis', 'payment')->viewData('summary'))->toMatchArray(['count' => 1, 'total' => $expenses]);

        $salaryTab = rptTab(RptSalaryTab::class, $day, $day, $admin);

        expect($salaryTab->viewData('summary'))->toMatchArray(['count' => 1, 'net' => $salaries]);

        expect($salaryTab->call('setBasis', 'payment')->viewData('summary'))->toMatchArray(['count' => 1, 'net' => $salaries]);

        expect(rptTab(RptSummaryTab::class, $day, $day, $admin)->viewData('figures'))
            ->toMatchArray(['income' => $income, 'expenses' => $expenses, 'salaries' => $salaries, 'balance' => $income - $expenses - $salaries]);
    }

    // The two days together hold exactly everything, once.
    expect((new FinancialSummary(ReportRange::resolve('custom', '2026-11-30', '2026-12-01')))->figures())
        ->toMatchArray(['income' => 30000, 'expenses' => 70000, 'salaries' => 110000]);
});

test('every report shows a clear message when the period has nothing in it', function () {
    $admin = User::factory()->admin()->create();

    // First with nothing in the database at all, then with data that sits in other periods.
    foreach ([false, true] as $withData) {
        if ($withData) {
            rptPaidTransaction('2026-11-10 10:00', 100);
            Expense::factory()->create(['expense_date' => '2026-11-10', 'amount' => 50, 'payment_status' => 'paid', 'payment_date' => '2026-11-10']);
            SalaryRecord::factory()->paid()->forPeriod('2026-11-01', '2026-11-15')->create(['payment_date' => '2026-11-20']);
        }

        rptTab(RptIncomeTab::class, '2026-01-01', '2026-01-31', $admin)
            ->assertViewHas('summary', fn ($s) => $s['transactions'] === 0 && $s['net'] === 0 && $s['reconciles'])
            ->assertSee('No paid transactions in this period')
            ->assertSee('₱0.00');

        rptTab(RptExpensesTab::class, '2026-01-01', '2026-01-31', $admin)
            ->assertViewHas('summary', fn ($s) => $s['count'] === 0 && $s['total'] === 0)
            ->assertSee('No expenses in this period')
            ->call('setBasis', 'payment')
            ->assertSee('No expenses were paid within these dates.');

        rptTab(RptSalaryTab::class, '2026-01-01', '2026-01-31', $admin)
            ->assertViewHas('summary', fn ($s) => $s['count'] === 0 && $s['net'] === 0)
            ->assertSee('No salary records in this period')
            ->call('setBasis', 'payment')
            ->assertSee('No salaries were paid within these dates.');

        rptTab(RptSummaryTab::class, '2026-01-01', '2026-01-31', $admin)
            ->assertViewHas('figures', fn ($f) => $f['income'] === 0 && $f['expenses'] === 0 && $f['salaries'] === 0 && $f['balance'] === 0)
            ->assertSee('No paid transactions in this period.')
            ->assertSee('No expenses were paid in this period.')
            ->assertSee('No salaries were paid in this period.')
            ->assertSee('₱0.00');
    }

    foreach (['income', 'expenses', 'salary', 'summary'] as $tab) {
        $this->actingAs($admin)->get("/reports?report={$tab}&preset=today")->assertOk();
    }
});

test('reports never list or count the same record twice', function () {
    $admin = User::factory()->admin()->create();

    // One paid transaction with several completed services from different categories and employees.
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-11-10 10:00')]);

    foreach ([100, 200, 300, 400] as $price) {
        TransactionDetail::factory()->create([
            'service_transaction_id' => $transaction->id,
            'service_id' => Service::factory()->create(['price' => $price])->id,
            // The last line has nobody assigned (data that should not normally exist), and is still counted once.
            'assigned_employee_id' => $price === 400 ? null : Employee::factory()->create()->id,
            'service_price' => $price,
            'discount_amount' => 0,
            'service_status' => ServiceStatus::Completed,
            'net_amount' => 0,
            'commission' => 0,
        ]);
    }

    $transaction->recalculate();

    $income = rptTab(RptIncomeTab::class, '2026-11-01', '2026-11-30', $admin);
    $summary = $income->viewData('summary');

    expect($summary)->toMatchArray(['transactions' => 1, 'performed' => 4, 'gross' => 100000, 'net' => 100000, 'commission' => 30000, 'reconciles' => true]);

    foreach (['categories', 'services', 'employees'] as $group) {
        $rows = $income->viewData($group);

        expect($rows)->toHaveCount(4)
            ->and($rows->sum('performed'))->toBe(4)
            ->and($rows->sum('net'))->toBe(100000)
            ->and($rows->sum('commission'))->toBe(30000);
    }

    $income->assertSee('Unassigned');

    expect($income->viewData('details')->total())->toBe(1);

    expect($income->call('setDetail', 'services')->viewData('details')->total())->toBe(4);

    // Expenses: three of one category, none duplicated by the category breakdown or the list.
    foreach ([100, 200, 300] as $amount) {
        Expense::factory()->create(['expense_date' => '2026-11-10', 'amount' => $amount, 'category' => 'laundry']);
    }

    $expenses = rptTab(RptExpensesTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($expenses->viewData('summary'))->toMatchArray(['count' => 3, 'total' => 60000])
        ->and($expenses->viewData('categories')->sum('count'))->toBe(3)
        ->and($expenses->viewData('categories')->sum('total'))->toBe(60000)
        ->and($expenses->viewData('records')->total())->toBe(3);

    // Salaries: one employee with two records in the same month, each counted once.
    $employee = Employee::factory()->create();

    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $employee->id, 'basic_salary' => 1000]);
    SalaryRecord::factory()->forPeriod('2026-11-16', '2026-11-30')->create(['employee_id' => $employee->id, 'basic_salary' => 2000]);

    $salary = rptTab(RptSalaryTab::class, '2026-11-01', '2026-11-30', $admin);

    expect($salary->viewData('summary'))->toMatchArray(['count' => 2, 'basic' => 300000, 'net' => 300000])
        ->and($salary->viewData('records')->total())->toBe(2);

    // The financial summary counts only what is paid, and each row once.
    $figures = rptTab(RptSummaryTab::class, '2026-11-01', '2026-11-30', $admin)->viewData('figures');

    expect($figures)->toMatchArray(['income_count' => 1, 'income' => 100000, 'expenses_count' => 0, 'salaries_count' => 0]);
});

test('viewing and verifying the reports changes no data', function () {
    $admin = User::factory()->admin()->create();

    rptPaidTransaction('2026-11-10 10:00', 500);
    Expense::factory()->create(['expense_date' => '2026-11-12', 'amount' => 300]);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create();

    $before = rptSnapshot();

    foreach (['income', 'expenses', 'salary', 'summary'] as $tab) {
        foreach (['preset=today', 'preset=this_month', 'preset=custom&from=2026-11-01&to=2026-11-30'] as $query) {
            $this->actingAs($admin)->get("/reports?report={$tab}&{$query}")->assertOk();
        }
    }

    $this->artisan('reports:verify', ['--from' => '2026-11-01', '--to' => '2026-11-30'])->assertSuccessful();

    expect(rptSnapshot())->toBe($before);
});

test('the reports do not get in the way of the rest of the application', function () {
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();

    foreach (['/dashboard', '/transactions', '/transactions/create', '/expenses', '/expenses/create', '/salaries', '/salaries/create',
        '/services', '/employees', '/session-timer', '/users', '/service-categories'] as $url) {
        $this->actingAs($admin)->get($url)->assertOk();
    }

    foreach (['/dashboard', '/transactions', '/transactions/create', '/expenses', '/expenses/create', '/services', '/session-timer'] as $url) {
        $this->actingAs($desk)->get($url)->assertOk();
    }
});

test('the reports stay accurate and keep the same number of queries with a large number of records', function () {
    $admin = User::factory()->admin()->create();
    $services = Service::factory()->count(5)->create()->pluck('id')->all();
    $employees = Employee::factory()->count(8)->create()->pluck('id')->all();
    $salaryEmployees = Employee::factory()->count(30)->create()->pluck('id')->all();

    $urls = [
        'income' => '/reports?report=income&preset=custom&from=2026-11-01&to=2026-11-30',
        'expenses' => '/reports?report=expenses&preset=custom&from=2026-11-01&to=2026-11-30',
        'salary' => '/reports?report=salary&preset=custom&from=2026-11-01&to=2026-11-30',
        'summary' => '/reports?report=summary&preset=custom&from=2026-11-01&to=2026-11-30',
    ];

    $countQueries = function (string $url) use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get($url)->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    // A handful of records first.
    $tx = rptBulkTransactions(1, 3, $services, $employees, $admin->id);
    $exp = rptBulkExpenses(1, 3, $admin->id);
    $sal = rptBulkSalaries(1, 3, $salaryEmployees, $admin->id);

    $small = array_map($countQueries, $urls);

    // Then hundreds.
    $tx = rptAdd($tx, rptBulkTransactions(4, 250, $services, $employees, $admin->id));
    $exp = rptAdd($exp, rptBulkExpenses(4, 150, $admin->id));
    $sal = rptAdd($sal, rptBulkSalaries(4, 30, $salaryEmployees, $admin->id));

    expect(array_map($countQueries, $urls))->toBe($small);

    // The figures are still exactly what was inserted.
    expect($tx['transactions'])->toBe(250)->and($exp['count'])->toBe(150)->and($sal['count'])->toBe(30);

    expect(rptTab(RptIncomeTab::class, '2026-11-01', '2026-11-30', $admin)->viewData('summary'))->toMatchArray($tx + ['reconciles' => true]);
    expect(rptTab(RptExpensesTab::class, '2026-11-01', '2026-11-30', $admin)->viewData('summary'))->toMatchArray($exp);
    expect(rptTab(RptSalaryTab::class, '2026-11-01', '2026-11-30', $admin)->viewData('summary'))->toMatchArray($sal + ['reconciles' => true]);

    expect(rptTab(RptSummaryTab::class, '2026-11-01', '2026-11-30', $admin)->viewData('figures'))->toMatchArray([
        'income' => $tx['net'],
        'income_count' => 250,
        'expenses' => $exp['paid'],
        'expenses_count' => $exp['paid_count'],
        'salaries' => $sal['paid'],
        'salaries_count' => $sal['paid_count'],
        'balance' => $tx['net'] - $exp['paid'] - $sal['paid'],
    ]);

    // The independent check agrees on all of it.
    $this->artisan('reports:verify', ['--from' => '2026-11-01', '--to' => '2026-11-30'])->assertSuccessful();
});