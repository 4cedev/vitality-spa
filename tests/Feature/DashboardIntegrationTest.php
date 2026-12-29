<?php

use App\Enums\ServiceStatus;
use App\Livewire\Dashboard\Index as DviDashboard;
use App\Livewire\Expenses\Create as DviAddExpense;
use App\Livewire\Reports\Summary as DviReportSummary;
use App\Livewire\Salaries\Create as DviPrepareSalary;
use App\Livewire\Salaries\Payment as DviSalaryPayment;
use App\Livewire\Transactions\Payment as DviTransactionPayment;
use App\Livewire\Transactions\ServiceLines as DviServiceLines;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\DashboardStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-16 08:00:00'));
});

function dviPage(User $user)
{
    return Livewire::actingAs($user)->test(DviDashboard::class);
}

function dviCard($page, string $key): array
{
    return $page->viewData('cards')->get($key);
}

// One customer visit, run through the real screens. The services are done at $servedAt and
// the transaction is paid at $paidAt (or left unpaid).
function dviVisit(User $user, Employee $employee, string $customer, array $prices, string $servedAt, ?string $paidAt, array $discounts = [], array $cancel = []): ServiceTransaction
{
    $moment = Carbon::parse($servedAt);
    test()->travelTo($moment);

    $transaction = ServiceTransaction::factory()->create([
        'created_by' => $user->id,
        'transacted_at' => $moment->copy()->subHour(),
        'primary_customer_name' => $customer,
    ]);

    $lines = Livewire::actingAs($user)->test(DviServiceLines::class, ['transaction' => $transaction]);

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
        test()->travelTo(Carbon::parse($paidAt));

        $transaction = $transaction->fresh();

        Livewire::actingAs($user)->test(DviTransactionPayment::class, ['transaction' => $transaction])
            ->call('markPaid', $transaction->net_amount)
            ->assertHasNoErrors();
    }

    return $transaction->fresh();
}

// A transaction with one service that is started (or left pending), run through the real screens.
function dviOpen(User $user, ?Employee $employee, string $customer, float|int $price, string $recordedAt, ?string $startedAt): array
{
    test()->travelTo(Carbon::parse($recordedAt));

    $transaction = ServiceTransaction::factory()->create([
        'created_by' => $user->id,
        'transacted_at' => Carbon::parse($recordedAt),
        'primary_customer_name' => $customer,
    ]);

    test()->travelTo(Carbon::parse($startedAt ?? $recordedAt));

    $service = Service::factory()->create(['price' => $price, 'duration' => 60]);
    $lines = Livewire::actingAs($user)->test(DviServiceLines::class, ['transaction' => $transaction]);
    $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');

    $detail = $transaction->details()->orderBy('id')->get()->last();

    if ($employee) {
        $lines->call('assignEmployee', $detail->id, (string) $employee->id);

        if ($startedAt) {
            $lines->call('changeStatus', $detail->id, 'in_progress');
        }
    }

    return [$transaction->fresh(), $detail->fresh()];
}

function dviSnapshot(): array
{
    return collect(['service_transactions', 'transaction_details', 'expenses', 'salary_records', 'employees', 'services', 'users'])
        ->mapWithKeys(fn ($table) => [$table => [DB::table($table)->count(), DB::table($table)->max('updated_at')]])
        ->all();
}

test('a full day runs through the real screens and every dashboard figure is right', function () {
    $admin = User::factory()->admin()->create(['name' => 'Owner']);
    $desk = User::factory()->frontDesk()->create(['name' => 'Front Desk']);
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);

    // 1. The day at the front desk.
    dviVisit($desk, $maria, 'Customer A', [500], '2026-12-16 09:00', '2026-12-16 09:30', [0 => 50]);          // net 450, paid today
    dviVisit($desk, $ana, 'Customer B', [1000, 300], '2026-12-16 10:30', '2026-12-16 11:00', [], [1]);        // net 1,000, one service cancelled
    dviVisit($desk, $maria, 'Customer C', [800], '2026-12-15 20:00', '2026-12-16 08:30');                      // finished yesterday, paid today
    dviVisit($desk, $ana, 'Customer D', [600], '2026-12-16 09:10', null);                                      // finished, not paid yet
    [$overdue, $overdueLine] = dviOpen($desk, $ana, 'Customer E', 700, '2026-12-16 12:30', '2026-12-16 13:00');  // started, past its time
    dviOpen($desk, $maria, 'Customer F', 200, '2026-12-16 14:00', '2026-12-16 14:30');                         // started, on time
    dviOpen($desk, null, 'Customer G', 100, '2026-12-16 14:50', null);                                         // pending, nobody assigned

    // 2. Money going out, recorded and paid today.
    $this->travelTo(Carbon::parse('2026-12-16 15:00:00'));

    foreach ([['2026-12-10', 'supplies', 'Paid today, spent last week', 300, '2026-12-16'], ['2026-12-16', 'utilities', 'Electricity still owed', 5000, null]] as [$spent, $category, $description, $amount, $paidOn]) {
        $form = Livewire::actingAs($admin)->test(DviAddExpense::class)
            ->set('expense_date', $spent)->set('category', $category)->set('description', $description)
            ->set('amount', (string) $amount)->set('payment_status', $paidOn ? 'paid' : 'unpaid');

        if ($paidOn) {
            $form->set('payment_date', $paidOn);
        }

        $form->call('save')->assertHasNoErrors();
    }

    Livewire::actingAs($admin)->test(DviPrepareSalary::class)
        ->set('employee_id', (string) $maria->id)->set('pay_period_start', '2026-11-01')->set('pay_period_end', '2026-11-30')
        ->set('basic_salary', '5000')->call('save')->assertHasNoErrors();

    Livewire::actingAs($admin)->test(DviSalaryPayment::class, ['record' => SalaryRecord::first()])
        ->set('payment_date', '2026-12-16')->call('markPaid')->assertHasNoErrors();

    // 3. The administrator's dashboard.
    $page = dviPage($admin);

    expect(dviCard($page, 'income')['value'])->toBe('₱2,250.00')                    // 450 + 1,000 + 800
        ->and(dviCard($page, 'income')['hint'])->toBe('From 3 paid transactions today')
        ->and(dviCard($page, 'transactions')['value'])->toBe('6')                    // A, B, D, E, F, G (C was recorded yesterday)
        ->and(dviCard($page, 'in_progress'))->toMatchArray(['value' => '2', 'hint' => '1 past expected time', 'alert' => true])
        ->and(dviCard($page, 'expenses'))->toMatchArray(['value' => '₱300.00', 'hint' => '1 expense paid today']);

    $activity = $page->viewData('activityCards');

    expect($activity['pending'])->toMatchArray(['value' => '1', 'hint' => '1 needs an employee'])
        ->and($activity['in_progress']['value'])->toBe('2')
        ->and($activity['completed']['value'])->toBe('3');                           // A, B and D (C ended yesterday, B's cancelled service is not counted)

    expect($page->viewData('ongoing')->map(fn ($d) => $d->transaction->primary_customer_name)->all())->toBe(['Customer E', 'Customer F']);

    expect($page->viewData('recent')->pluck('primary_customer_name')->all())
        ->toBe(['Customer G', 'Customer F', 'Customer E', 'Customer B', 'Customer D', 'Customer A', 'Customer C']);

    expect($page->viewData('recent')->pluck('payment_status.value', 'primary_customer_name')->all())->toBe([
        'Customer G' => 'unpaid', 'Customer F' => 'unpaid', 'Customer E' => 'unpaid', 'Customer B' => 'paid',
        'Customer D' => 'unpaid', 'Customer A' => 'paid', 'Customer C' => 'paid',
    ]);

    // Today: 2,250 income - 300 paid expenses - 5,000 paid salary = a shortfall. The unpaid electricity is information only.
    expect($page->viewData('finance')['figures'])->toMatchArray([
        'income' => 225000, 'income_count' => 3, 'expenses' => 30000, 'expenses_count' => 1,
        'salaries' => 500000, 'salaries_count' => 1, 'balance' => -305000,
    ]);
    expect($page->viewData('finance')['notCounted']['unpaid_expenses'])->toMatchArray(['count' => 1, 'cents' => 500000]);

    $page->assertSee('Customer G')->assertSee('1 past expected time')->assertSee('Shortfall: more paid out than received in this period.');

    // 4. The dashboard agrees with the Reports page, for the day and for the month.
    foreach (['today' => ['2026-12-16', '2026-12-16'], 'month' => ['2026-12-01', '2026-12-31']] as $period => [$from, $to]) {
        $report = Livewire::actingAs($admin)->test(DviReportSummary::class, ['from' => $from, 'to' => $to])->viewData('figures');
        $board = dviPage($admin)->call('setFinancePeriod', $period)->viewData('finance')['figures'];

        foreach (['income', 'income_count', 'expenses', 'expenses_count', 'salaries', 'salaries_count', 'balance'] as $key) {
            expect($board[$key])->toBe($report[$key]);
        }
    }

    // 5. Front Desk sees the activity but never the money totals.
    $deskPage = dviPage($desk);

    expect($deskPage->viewData('cards')->keys()->all())->toBe(['transactions', 'in_progress'])
        ->and($deskPage->viewData('finance'))->toBeNull()
        ->and($deskPage->viewData('recent')->count())->toBe(7);

    $html = $this->actingAs($desk)->get('/dashboard')->assertOk()->getContent();

    foreach (['Service income today', 'Paid expenses today', 'Financial overview', 'Cash balance', '2,250.00', '5,000.00'] as $text) {
        expect($html)->not->toContain($text);
    }

    // 6. The independent check agrees.
    $this->artisan('dashboard:verify')->assertSuccessful();

    // 7. The figures follow the records. Customer D pays, and Customer E's service is finished.
    $this->travelTo(Carbon::parse('2026-12-16 15:05:00'));

    $d = ServiceTransaction::where('primary_customer_name', 'Customer D')->first();
    Livewire::actingAs($desk)->test(DviTransactionPayment::class, ['transaction' => $d])->call('markPaid', $d->net_amount)->assertHasNoErrors();

    Livewire::actingAs($desk)->test(DviServiceLines::class, ['transaction' => $overdue])->call('changeStatus', $overdueLine->id, 'completed');

    $this->actingAs($admin);

    $page->call('$refresh');

    expect(dviCard($page, 'income'))->toMatchArray(['value' => '₱2,850.00', 'hint' => 'From 4 paid transactions today'])
        ->and(dviCard($page, 'in_progress'))->toMatchArray(['value' => '1', 'hint' => 'Being performed now', 'alert' => false])
        ->and($page->viewData('activityCards')['completed']['value'])->toBe('4')
        ->and($page->viewData('finance')['figures']['balance'])->toBe(285000 - 30000 - 500000)
        ->and($page->viewData('recent')->firstWhere('primary_customer_name', 'Customer D')->payment_status->value)->toBe('paid');

    $this->artisan('dashboard:verify')->assertSuccessful();
    $this->artisan('reports:verify')->assertSuccessful();
    $this->artisan('salary:verify')->assertSuccessful();
    $this->artisan('expenses:verify')->assertSuccessful();
    $this->artisan('timer:verify')->assertSuccessful();
});

test('an empty database shows zeros and friendly messages for both roles', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $page = dviPage($user);

        expect(dviCard($page, 'transactions')['value'])->toBe('0')
            ->and(dviCard($page, 'in_progress')['value'])->toBe('0')
            ->and($page->viewData('activityCards')['pending']['value'])->toBe('0')
            ->and($page->viewData('activityCards')['completed']['value'])->toBe('0')
            ->and($page->viewData('recent'))->toHaveCount(0)
            ->and($page->viewData('ongoing'))->toHaveCount(0);

        $page->assertSee('No transactions have been recorded yet.')->assertSee('No services are in progress right now.');

        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    $admin = User::factory()->admin()->create();
    $page = dviPage($admin);

    expect(dviCard($page, 'income')['value'])->toBe('₱0.00')
        ->and(dviCard($page, 'expenses')['value'])->toBe('₱0.00')
        ->and($page->viewData('finance')['figures'])->toMatchArray(['income' => 0, 'expenses' => 0, 'salaries' => 0, 'balance' => 0]);

    $this->artisan('dashboard:verify')->assertSuccessful();
});

test('the last moment of a day and the first moment of the next fall in exactly one day', function () {
    $employee = Employee::factory()->create();

    foreach (['2026-12-15 23:59:59', '2026-12-16 00:00:00'] as $moment) {
        $transaction = ServiceTransaction::factory()->create(['transacted_at' => Carbon::parse($moment), 'payment_status' => 'paid', 'paid_at' => Carbon::parse($moment)]);

        TransactionDetail::factory()->create([
            'service_transaction_id' => $transaction->id,
            'service_id' => Service::factory()->create(['price' => 100])->id,
            'assigned_employee_id' => $employee->id,
            'service_price' => 100, 'discount_amount' => 0, 'net_amount' => 0, 'commission' => 0,
            'service_status' => ServiceStatus::Completed,
            'started_at' => Carbon::parse($moment)->subHour(), 'ended_at' => Carbon::parse($moment),
        ]);

        $transaction->recalculate();

        Expense::factory()->create(['expense_date' => '2026-12-14', 'amount' => 50, 'payment_status' => 'paid', 'payment_date' => Carbon::parse($moment)->format('Y-m-d')]);
    }

    $yesterday = new DashboardStats(Carbon::parse('2026-12-15 12:00:00'));
    $today = new DashboardStats(Carbon::parse('2026-12-16 12:00:00'));

    foreach ([$yesterday, $today] as $stats) {
        expect($stats->overview(true))->toMatchArray(['transactions' => 1, 'income' => 10000, 'income_count' => 1, 'expenses' => 5000, 'expenses_count' => 1])
            ->and($stats->activity()['completed_today'])->toBe(1);
    }

    $both = (new DashboardStats(Carbon::parse('2026-12-16 12:00:00')))->financialPeriod('month');

    expect($both->from)->toBe('2026-12-01');

    $this->artisan('dashboard:verify', ['--date' => '2026-12-15'])->assertSuccessful();
    $this->artisan('dashboard:verify', ['--date' => '2026-12-16'])->assertSuccessful();
});

test('every section is for the right people', function () {
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();

    $this->get('/dashboard')->assertRedirect('/login');
    Livewire::test(DviDashboard::class)->assertForbidden();

    $this->actingAs($admin)->get('/dashboard')->assertOk()
        ->assertSeeInOrder(['Business overview', 'Service activity', 'Recent transactions', 'Financial overview']);

    $this->actingAs($desk)->get('/dashboard')->assertOk()
        ->assertSeeInOrder(['Business overview', 'Service activity', 'Recent transactions'])
        ->assertDontSee('Financial overview');
});

test('the dashboard changes no data', function () {
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create(['transacted_at' => now()]);
    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id, 'assigned_employee_id' => $employee->id, 'service_status' => ServiceStatus::InProgress, 'started_at' => now()->subMinutes(5), 'duration' => 60]);
    Expense::factory()->create(['expense_date' => now()->format('Y-m-d'), 'amount' => 100]);

    $before = dviSnapshot();

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        foreach (['/dashboard', '/dashboard?finance=month'] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
        }
    }

    $this->artisan('dashboard:verify')->assertSuccessful();

    // Only the two users made for this test differ.
    $after = dviSnapshot();
    unset($before['users'], $after['users']);

    expect($after)->toBe($before);
});

test('no business figures are written into the dashboard files', function () {
    foreach ([
        app_path('Livewire/Dashboard/Index.php'),
        app_path('Support/DashboardStats.php'),
        resource_path('views/livewire/dashboard/index.blade.php'),
        resource_path('views/dashboard.blade.php'),
    ] as $file) {
        expect(preg_match('/₱\s*\d/u', file_get_contents($file)))->toBe(0, "{$file} contains a written-in amount");
    }
});

test('different data gives different figures', function () {
    $admin = User::factory()->admin()->create();

    $first = dviPage($admin);
    $before = [dviCard($first, 'transactions')['value'], dviCard($first, 'income')['value']];

    $transaction = ServiceTransaction::factory()->create(['transacted_at' => now(), 'payment_status' => 'paid', 'paid_at' => now()]);
    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id, 'service_price' => 321, 'discount_amount' => 0, 'net_amount' => 0, 'commission' => 0,
        'service_status' => ServiceStatus::Completed, 'started_at' => now()->subHour(), 'ended_at' => now(),
    ]);
    $transaction->recalculate();

    $second = dviPage($admin);

    expect($before)->toBe(['0', '₱0.00'])
        ->and([dviCard($second, 'transactions')['value'], dviCard($second, 'income')['value']])->toBe(['1', '₱321.00']);
});

test('the dashboard does not get in the way of the rest of the application', function () {
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();

    foreach (['/dashboard', '/transactions', '/transactions/create', '/expenses', '/expenses/create', '/salaries', '/salaries/create',
        '/reports', '/services', '/employees', '/session-timer', '/users', '/service-categories'] as $url) {
        $this->actingAs($admin)->get($url)->assertOk();
    }

    foreach (['/dashboard', '/transactions', '/transactions/create', '/expenses', '/expenses/create', '/services', '/session-timer'] as $url) {
        $this->actingAs($desk)->get($url)->assertOk();
    }

    foreach (['/reports', '/salaries', '/employees'] as $url) {
        $this->actingAs($desk)->get($url)->assertForbidden();
    }
});

test('the whole dashboard keeps the same number of queries and loads only small lists', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    $queries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs($admin)->get('/dashboard?finance=month')->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return $log;
    };

    $add = function (int $n) use ($employee) {
        foreach (range(1, $n) as $i) {
            $transaction = ServiceTransaction::factory()->create(['transacted_at' => now()->subMinutes($i), 'payment_status' => 'paid', 'paid_at' => now()]);

            TransactionDetail::factory()->create([
                'service_transaction_id' => $transaction->id, 'assigned_employee_id' => $employee->id,
                'service_status' => ServiceStatus::Completed, 'service_price' => 100, 'discount_amount' => 0, 'net_amount' => 0, 'commission' => 0,
                'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(5),
            ]);

            $transaction->recalculate();

            $open = ServiceTransaction::factory()->create(['transacted_at' => now()->subMinutes($i)]);

            TransactionDetail::factory()->create([
                'service_transaction_id' => $open->id, 'assigned_employee_id' => $employee->id,
                'service_status' => ServiceStatus::InProgress, 'started_at' => now()->subMinutes($i), 'duration' => 60,
            ]);

            Expense::factory()->create(['expense_date' => now()->format('Y-m-d'), 'amount' => 10, 'payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);
        }
    };

    $add(3);
    $small = count($queries());

    $add(40);
    $log = collect($queries());

    expect($log->count())->toBe($small);

    $clean = fn (string $sql) => str_replace(['"', '`'], '', strtolower($sql));

    // The recent list is limited by the database, and only the listed services are loaded in full.
    expect($log->contains(fn ($q) => str_contains($clean($q['query']), 'from service_transactions') && str_contains($clean($q['query']), 'limit 10')))->toBeTrue();

    $listed = $log->first(fn ($q) => str_contains($clean($q['query']), 'from transaction_details where id in ('));

    expect($listed)->not->toBeNull()
        ->and(count($listed['bindings']))->toBeLessThanOrEqual(DashboardStats::ONGOING_LIMIT);

    $page = dviPage($admin);

    expect($page->viewData('ongoing'))->toHaveCount(8)
        ->and($page->viewData('recent'))->toHaveCount(10);
});

test('the page refreshes itself only while it is visible', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/dashboard')->assertSee('wire:poll.60s.visible', false);
    }
});