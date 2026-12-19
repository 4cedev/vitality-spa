<?php

use App\Enums\ServiceStatus;
use App\Livewire\Dashboard\Index as OvwDashboard;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\DashboardStats;
use App\Support\ExpenseReport;
use App\Support\IncomeReport;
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

function ovwPage(?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())->test(OvwDashboard::class);
}

function ovwCard($page, string $key): array
{
    return $page->viewData('cards')->get($key);
}

function ovwLine(ServiceTransaction $transaction, float|int $price, ServiceStatus $status, array $extra = []): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['price' => $price])->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'service_price' => $price,
        'discount_amount' => 0,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ], $extra));
}

// A paid transaction with one completed service (and optionally a cancelled one).
function ovwPaid(string $paidAt, float|int $price, ?string $recordedAt = null, bool $withCancelled = false): ServiceTransaction
{
    $transaction = ServiceTransaction::factory()->create([
        'transacted_at' => Carbon::parse($recordedAt ?? $paidAt),
        'payment_status' => 'paid',
        'paid_at' => Carbon::parse($paidAt),
    ]);

    ovwLine($transaction, $price, ServiceStatus::Completed);

    if ($withCancelled) {
        ovwLine($transaction, 7777, ServiceStatus::Cancelled);
    }

    $transaction->recalculate();

    return $transaction->fresh();
}

function ovwExpense(string $spent, float|int $amount, ?string $paidOn = null): Expense
{
    return Expense::factory()->create([
        'expense_date' => $spent,
        'amount' => $amount,
        'payment_status' => $paidOn ? 'paid' : 'unpaid',
        'payment_date' => $paidOn,
    ]);
}

test('guests cannot use the dashboard component', function () {
    Livewire::test(OvwDashboard::class)->assertForbidden();
});

test('an empty day shows zeros and friendly hints instead of errors', function () {
    $admin = ovwPage()
        ->assertSee('No paid transactions yet today')
        ->assertSee('None recorded yet today')
        ->assertSee('None right now')
        ->assertSee('No expenses paid yet today');

    expect(ovwCard($admin, 'income')['value'])->toBe('₱0.00')
        ->and(ovwCard($admin, 'transactions')['value'])->toBe('0')
        ->and(ovwCard($admin, 'in_progress')['value'])->toBe('0')
        ->and(ovwCard($admin, 'expenses')['value'])->toBe('₱0.00');

    $desk = ovwPage(User::factory()->frontDesk()->create());

    expect(ovwCard($desk, 'transactions')['value'])->toBe('0')
        ->and(ovwCard($desk, 'in_progress')['value'])->toBe('0');
});

test('the four cards have the right labels and order for the administrator', function () {
    $page = ovwPage();

    expect($page->viewData('cards')->map(fn ($card) => $card['label'])->values()->all())->toBe([
        'Service income today', 'Transactions today', 'Services in progress', 'Paid expenses today',
    ]);
});

test('service income counts only transactions paid today, to the second', function () {
    ovwPaid('2026-12-15 23:59:59', 100);   // the day before
    ovwPaid('2026-12-16 00:00:00', 200);   // the first moment of today
    ovwPaid('2026-12-16 09:00:00', 300);
    ovwPaid('2026-12-16 23:59:59', 400);   // the last moment of today
    ovwPaid('2026-12-17 00:00:00', 800);   // the day after

    $page = ovwPage();

    expect(ovwCard($page, 'income')['value'])->toBe('₱900.00')
        ->and(ovwCard($page, 'income')['hint'])->toBe('From 3 paid transactions today');
});

test('completed work that is not paid yet is not income', function () {
    $unpaid = ServiceTransaction::factory()->create(['transacted_at' => now()]);
    ovwLine($unpaid, 5000, ServiceStatus::Completed);
    $unpaid->recalculate();

    ovwPaid('2026-12-16 09:00:00', 250);

    $page = ovwPage();

    expect(ovwCard($page, 'income')['value'])->toBe('₱250.00')
        ->and(ovwCard($page, 'income')['hint'])->toBe('From 1 paid transaction today');
});

test('a cancelled service in a paid transaction is not income', function () {
    ovwPaid('2026-12-16 09:00:00', 500, withCancelled: true);

    expect(ovwCard(ovwPage(), 'income')['value'])->toBe('₱500.00');
});

test('the income card matches the income report and the completed services behind it', function () {
    ovwPaid('2026-12-16 09:00:00', 500, withCancelled: true);
    ovwPaid('2026-12-16 11:00:00', 1200.5);
    ovwPaid('2026-12-14 09:00:00', 999);

    $report = (new IncomeReport(ReportRange::resolve('today')))->summary();

    $lines = (int) round((float) DB::table('transaction_details')
        ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
        ->where('service_transactions.payment_status', 'paid')
        ->where('transaction_details.service_status', 'completed')
        ->whereBetween('service_transactions.paid_at', ['2026-12-16 00:00:00', '2026-12-16 23:59:59'])
        ->sum('transaction_details.net_amount') * 100);

    $figures = (new DashboardStats)->overview(true);

    expect($figures['income'])->toBe($report['net'])
        ->and($figures['income'])->toBe($lines)
        ->and($figures['income'])->toBe(170050)
        ->and($figures['income_count'])->toBe($report['transactions']);
});

test('the transaction count uses the day the transaction was recorded', function () {
    ServiceTransaction::factory()->create(['transacted_at' => Carbon::parse('2026-12-16 08:00:00')]);                    // unpaid, recorded today
    ovwPaid('2026-12-16 09:00:00', 100, '2026-12-15 23:59:59');                                                           // recorded yesterday, paid today
    ovwPaid('2026-12-16 09:30:00', 100, '2026-12-16 00:00:00');                                                           // recorded today, paid today
    ServiceTransaction::factory()->create(['transacted_at' => Carbon::parse('2026-12-17 00:00:00')]);                    // recorded tomorrow

    $page = ovwPage();

    expect(ovwCard($page, 'transactions')['value'])->toBe('2')
        ->and(ovwCard($page, 'transactions')['hint'])->toBe('Recorded since midnight');
});

test('the transaction count includes paid and unpaid transactions', function () {
    ovwPaid('2026-12-16 09:00:00', 100);
    ServiceTransaction::factory()->count(2)->create(['transacted_at' => now()]);

    expect(ovwCard(ovwPage(), 'transactions')['value'])->toBe('3');
});

test('only services in progress are counted, whatever day they started', function () {
    $transaction = ServiceTransaction::factory()->create(['transacted_at' => now()]);

    ovwLine($transaction, 100, ServiceStatus::Pending);
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(10), 'duration' => 60]);
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subDay(), 'duration' => 60]);
    ovwLine($transaction, 100, ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()]);
    ovwLine($transaction, 100, ServiceStatus::Cancelled);

    $page = ovwPage();

    expect(ovwCard($page, 'in_progress')['value'])->toBe('2');
});

test('services past their expected time are called out in words', function () {
    $transaction = ServiceTransaction::factory()->create(['transacted_at' => now()]);

    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(10), 'duration' => 60]);      // on time
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(90), 'duration' => 60]);      // 30 minutes over
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subHours(5), 'duration' => null]);       // no duration, never late

    $page = ovwPage();

    expect(ovwCard($page, 'in_progress'))->toMatchArray(['value' => '3', 'hint' => '1 past expected time', 'alert' => true]);

    $page->assertSee('1 past expected time');
});

test('services in progress that are all on time say so and are not flagged', function () {
    $transaction = ServiceTransaction::factory()->create(['transacted_at' => now()]);
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(10), 'duration' => 60]);

    expect(ovwCard(ovwPage(), 'in_progress'))->toMatchArray(['value' => '1', 'hint' => 'Being performed now', 'alert' => false]);
});

test('paid expenses are counted by their payment date, not the day they were spent', function () {
    ovwExpense('2026-12-10', 300, '2026-12-16');      // spent last week, paid today: counts
    ovwExpense('2026-12-16', 200.5, '2026-12-16');    // spent and paid today: counts
    ovwExpense('2026-12-16', 5000);                    // spent today but not paid: does not count
    ovwExpense('2026-12-01', 700, '2026-12-15');      // paid yesterday: does not count

    $page = ovwPage();

    expect(ovwCard($page, 'expenses')['value'])->toBe('₱500.50')
        ->and(ovwCard($page, 'expenses')['hint'])->toBe('2 expenses paid today');
});

test('unpaid expenses are never treated as paid', function () {
    ovwExpense('2026-12-16', 1000);
    ovwExpense('2026-12-16', 250, '2026-12-16');

    $page = ovwPage();

    expect(ovwCard($page, 'expenses')['value'])->toBe('₱250.00')
        ->and(ovwCard($page, 'expenses')['hint'])->toBe('1 expense paid today');
});

test('the expense card matches the expense report and the model helper', function () {
    ovwExpense('2026-12-10', 300, '2026-12-16');
    ovwExpense('2026-12-16', 0.1, '2026-12-16');
    ovwExpense('2026-12-16', 0.2, '2026-12-16');

    $figures = (new DashboardStats)->overview(true);
    $range = ReportRange::resolve('today');

    expect($figures['expenses'])->toBe((new ExpenseReport($range, 'payment'))->summary()['paid'])
        ->and($figures['expenses'])->toBe(Expense::sumCents(Expense::paidBetween('2026-12-16', '2026-12-16')))
        ->and($figures['expenses'])->toBe(30030)
        ->and($figures['expenses_count'])->toBe(3);

    expect(ovwCard(ovwPage(), 'expenses')['value'])->toBe('₱300.30');
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    ovwPaid('2026-12-16 09:00:00', 1234567.5);
    ovwExpense('2026-12-16', 98765.4, '2026-12-16');

    $page = ovwPage()->assertSee('₱1,234,567.50')->assertSee('₱98,765.40');
});

test('front desk sees only the two operational cards and never the income or expense totals', function () {
    $desk = User::factory()->frontDesk()->create();
    ovwPaid('2026-12-16 09:00:00', 1234);
    ovwExpense('2026-12-16', 777, '2026-12-16');

    $html = $this->actingAs($desk)->get('/dashboard')->assertOk()->getContent();

    foreach (['777.00', 'Service income today', 'Paid expenses today', 'Financial overview'] as $text) {
        expect($html)->not->toContain($text);
    }

    expect(ovwPage($desk)->viewData('cards')->keys()->all())->toBe(['transactions', 'in_progress']);
});

test('front desk never triggers the income or expense queries', function () {
    $desk = User::factory()->frontDesk()->create();
    ovwPaid('2026-12-16 09:00:00', 1234);
    ovwExpense('2026-12-16', 777, '2026-12-16');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($desk)->get('/dashboard')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower($sql));
    DB::disableQueryLog();

    expect($queries->contains(fn ($sql) => str_contains($sql, 'expenses')))->toBeFalse()
        ->and($queries->contains(fn ($sql) => str_contains($sql, 'paid_at')))->toBeFalse();
});

test('the figures update when the underlying records change', function () {
    $page = ovwPage();

    expect(ovwCard($page, 'income')['value'])->toBe('₱0.00')
        ->and(ovwCard($page, 'transactions')['value'])->toBe('0')
        ->and(ovwCard($page, 'in_progress')['value'])->toBe('0')
        ->and(ovwCard($page, 'expenses')['value'])->toBe('₱0.00');

    // Work happens during the day.
    ovwPaid('2026-12-16 09:00:00', 500);
    ovwExpense('2026-12-16', 120, '2026-12-16');

    $running = ServiceTransaction::factory()->create(['transacted_at' => now()]);
    $line = ovwLine($running, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(5), 'duration' => 60]);

    $page->call('$refresh');

    expect(ovwCard($page, 'income')['value'])->toBe('₱500.00')
        ->and(ovwCard($page, 'transactions')['value'])->toBe('2')
        ->and(ovwCard($page, 'in_progress')['value'])->toBe('1')
        ->and(ovwCard($page, 'expenses')['value'])->toBe('₱120.00');

    // The service is finished and the second transaction is paid.
    $line->forceFill(['service_status' => ServiceStatus::Completed, 'ended_at' => now()])->save();
    $running->forceFill(['payment_status' => 'paid', 'paid_at' => now()])->save();
    $running->recalculate();

    $page->call('$refresh');

    expect(ovwCard($page, 'in_progress')['value'])->toBe('0')
        ->and(ovwCard($page, 'income')['value'])->toBe('₱600.00');
});

test('the cards roll over at midnight on their own', function () {
    $this->travelTo(Carbon::parse('2026-12-15 23:50:00'));

    ovwPaid('2026-12-15 23:30:00', 500);
    ovwExpense('2026-12-15', 120, '2026-12-15');

    $page = ovwPage();

    expect(ovwCard($page, 'income')['value'])->toBe('₱500.00')
        ->and(ovwCard($page, 'transactions')['value'])->toBe('1')
        ->and(ovwCard($page, 'expenses')['value'])->toBe('₱120.00');

    $this->travelTo(Carbon::parse('2026-12-16 00:05:00'));

    $page->call('$refresh');

    expect(ovwCard($page, 'income')['value'])->toBe('₱0.00')
        ->and(ovwCard($page, 'transactions')['value'])->toBe('0')
        ->and(ovwCard($page, 'expenses')['value'])->toBe('₱0.00');
});

test('the dashboard refreshes itself every minute', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/dashboard')->assertSee('wire:poll.60s', false);
    $this->actingAs(User::factory()->frontDesk()->create())->get('/dashboard')->assertSee('wire:poll.60s', false);
});

test('the stats class can be pointed at another day', function () {
    ovwPaid('2026-11-10 14:00:00', 800, '2026-11-10 13:00:00');
    ovwExpense('2026-11-01', 90, '2026-11-10');

    $transaction = ServiceTransaction::factory()->create(['transacted_at' => Carbon::parse('2026-11-10 12:00:00')]);
    ovwLine($transaction, 100, ServiceStatus::InProgress, ['started_at' => Carbon::parse('2026-11-10 12:00:00'), 'duration' => 30]);

    $stats = new DashboardStats(Carbon::parse('2026-11-10 15:00:00'));

    expect($stats->today()->from)->toBe('2026-11-10')
        ->and($stats->overview(true))->toBe([
            'transactions' => 2,
            'in_progress' => 1,
            'in_progress_overdue' => 1,
            'income' => 80000,
            'income_count' => 1,
            'expenses' => 9000,
            'expenses_count' => 1,
        ])
        ->and($stats->overview(false))->toBe(['transactions' => 2, 'in_progress' => 1, 'in_progress_overdue' => 1]);
});

test('the dashboard keeps the same number of queries however many records there are', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/dashboard')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    $add = function (int $n) {
        foreach (range(1, $n) as $i) {
            ovwPaid('2026-12-16 09:00:00', 100);
            ovwExpense('2026-12-16', 50, '2026-12-16');

            $running = ServiceTransaction::factory()->create(['transacted_at' => now()]);
            ovwLine($running, 100, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(5), 'duration' => 60]);
        }
    };

    $add(3);
    $small = $countQueries();

    $add(12);

    expect($countQueries())->toBe($small);
});