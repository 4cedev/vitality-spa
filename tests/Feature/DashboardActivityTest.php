<?php

use App\Enums\ServiceStatus;
use App\Livewire\Dashboard\Index as ActDashboard;
use App\Livewire\SessionTimer\Index as ActSessionTimer;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\DashboardStats;
use App\Support\SessionClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
});

function actPage(?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())->test(ActDashboard::class);
}

function actCard($page, string $key): array
{
    return $page->viewData('activityCards')[$key];
}

function actTransaction(array $attributes = []): ServiceTransaction
{
    return ServiceTransaction::factory()->create(array_merge(['transacted_at' => now(), 'primary_customer_name' => 'Lara Mendoza'], $attributes));
}

function actLine(?ServiceTransaction $transaction, ServiceStatus $status, array $extra = []): TransactionDetail
{
    $transaction ??= actTransaction();

    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage'])->id,
        'assigned_employee_id' => Employee::factory()->create(['full_name' => 'Maria Santos'])->id,
        'duration' => 60,
        'service_price' => 500,
        'discount_amount' => 0,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ], $extra));
}

function actRunning(array $extra = [], ?ServiceTransaction $transaction = null): TransactionDetail
{
    return actLine($transaction, ServiceStatus::InProgress, array_merge(['started_at' => now()->subMinutes(15), 'duration' => 60], $extra));
}

test('an empty day shows zero counts and friendly messages', function () {
    $page = actPage();

    expect(actCard($page, 'pending'))->toMatchArray(['value' => '0', 'hint' => 'Nothing waiting to start', 'alert' => false])
        ->and(actCard($page, 'in_progress'))->toMatchArray(['value' => '0', 'hint' => 'None right now', 'alert' => false])
        ->and(actCard($page, 'completed'))->toMatchArray(['value' => '0', 'hint' => 'None finished yet today', 'alert' => false]);

    $page->assertSee('No services are in progress right now.');
});

test('pending services are counted like the session timer counts them', function () {
    $transaction = actTransaction();
    actLine($transaction, ServiceStatus::Pending);
    actLine($transaction, ServiceStatus::Pending);
    actLine(actTransaction(), ServiceStatus::Pending);

    // A pending service in a paid transaction is not on the session timer, so it is not counted.
    actLine(actTransaction(['payment_status' => 'paid', 'paid_at' => now()]), ServiceStatus::Pending);

    $page = actPage();

    expect(actCard($page, 'pending'))->toMatchArray(['value' => '3', 'hint' => 'Waiting to start']);
});

test('pending services without an employee are called out', function () {
    $transaction = actTransaction();
    actLine($transaction, ServiceStatus::Pending);
    actLine($transaction, ServiceStatus::Pending, ['assigned_employee_id' => null]);

    expect(actCard(actPage(), 'pending'))->toMatchArray(['value' => '2', 'hint' => '1 needs an employee', 'alert' => true]);

    actLine($transaction, ServiceStatus::Pending, ['assigned_employee_id' => null]);

    expect(actCard(actPage(), 'pending'))->toMatchArray(['value' => '3', 'hint' => '2 need an employee', 'alert' => true]);

    actPage()->assertSee('2 need an employee');
});

test('in progress services are counted by status, whatever day they started', function () {
    $transaction = actTransaction();

    actLine($transaction, ServiceStatus::Pending);
    actRunning([], $transaction);
    actRunning(['started_at' => now()->subDay(), 'duration' => null], $transaction);
    actLine($transaction, ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()]);
    actLine($transaction, ServiceStatus::Cancelled, ['started_at' => now()->subHour()]);

    $page = actPage();

    expect(actCard($page, 'in_progress'))->toMatchArray(['value' => '2', 'hint' => 'Being performed now', 'alert' => false]);
});

test('services past their expected time are called out', function () {
    actRunning(['started_at' => now()->subMinutes(10), 'duration' => 60]);
    actRunning(['started_at' => now()->subMinutes(90), 'duration' => 60]);
    actRunning(['started_at' => now()->subHours(6), 'duration' => null]);

    expect(actCard(actPage(), 'in_progress'))->toMatchArray(['value' => '3', 'hint' => '1 past expected time', 'alert' => true]);
});

test('completed services are counted by the moment they ended today, to the second', function () {
    $transaction = actTransaction();

    foreach ([
        '2026-12-15 23:59:59' => false,   // the day before
        '2026-12-16 00:00:00' => true,    // the first moment of today
        '2026-12-16 09:30:00' => true,
        '2026-12-16 23:59:59' => true,    // the last moment of today
        '2026-12-17 00:00:00' => false,   // the day after
    ] as $endedAt => $counts) {
        actLine($transaction, ServiceStatus::Completed, ['started_at' => Carbon::parse($endedAt)->subHour(), 'ended_at' => Carbon::parse($endedAt)]);
    }

    $page = actPage();

    expect(actCard($page, 'completed'))->toMatchArray(['value' => '3', 'hint' => 'Finished since midnight']);
});

test('completed services count whether or not their transaction is paid', function () {
    actLine(actTransaction(), ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(10)]);
    actLine(actTransaction(['payment_status' => 'paid', 'paid_at' => now()]), ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(5)]);

    expect(actCard(actPage(), 'completed')['value'])->toBe('2');
});

test('a service finished yesterday and paid today is income today but not completed today', function () {
    $transaction = actTransaction(['payment_status' => 'paid', 'paid_at' => now()]);
    actLine($transaction, ServiceStatus::Completed, ['started_at' => now()->subDay()->subHour(), 'ended_at' => now()->subDay()]);

    expect(actCard(actPage(), 'completed')['value'])->toBe('0');
});

test('cancelled services are never counted as pending, in progress or completed', function () {
    $transaction = actTransaction();

    // Cancelled before starting, cancelled while running, and one with an end time today for good measure.
    actLine($transaction, ServiceStatus::Cancelled);
    actLine($transaction, ServiceStatus::Cancelled, ['started_at' => now()->subMinutes(20), 'assigned_employee_id' => null]);
    actLine($transaction, ServiceStatus::Cancelled, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(5)]);

    $page = actPage()->assertSee('No services are in progress right now.');

    expect(actCard($page, 'pending')['value'])->toBe('0')
        ->and(actCard($page, 'in_progress')['value'])->toBe('0')
        ->and(actCard($page, 'completed')['value'])->toBe('0')
        ->and($page->viewData('ongoing'))->toHaveCount(0);
});

test('the counts agree with the session timer', function () {
    $transaction = actTransaction();
    actLine($transaction, ServiceStatus::Pending);
    actLine($transaction, ServiceStatus::Pending, ['assigned_employee_id' => null]);
    actRunning([], $transaction);
    actRunning(['started_at' => now()->subMinutes(90)], $transaction);
    actLine($transaction, ServiceStatus::Cancelled);
    actLine(actTransaction(['payment_status' => 'paid', 'paid_at' => now()]), ServiceStatus::Pending);

    $timer = Livewire::actingAs(User::factory()->admin()->create())->test(ActSessionTimer::class);
    $page = actPage();

    expect((int) actCard($page, 'pending')['value'])->toBe($timer->viewData('pendingTotal'))
        ->and((int) actCard($page, 'in_progress')['value'])->toBe($timer->viewData('active')->count())
        ->and($page->viewData('activityCards')['in_progress']['alert'])->toBeTrue()
        ->and($timer->viewData('timeUpCount'))->toBe(1);
});

test('the in progress count matches the overview card', function () {
    actRunning();
    actRunning();

    $page = actPage();

    expect(actCard($page, 'in_progress')['value'])->toBe($page->viewData('cards')->get('in_progress')['value']);
});

test('the ongoing list shows the service, employee, customer, start time and duration', function () {
    $transaction = actTransaction(['primary_customer_name' => 'Lara Mendoza']);

    actRunning([
        'assigned_employee_id' => Employee::factory()->create(['full_name' => 'Ana Reyes'])->id,
        'service_id' => Service::factory()->create(['service_name' => 'Foot Spa'])->id,
        'started_at' => Carbon::parse('2026-12-16 09:45:00'),
        'duration' => 60,
    ], $transaction);

    actPage()
        ->assertSee('Currently ongoing')
        ->assertSee('Foot Spa')
        ->assertSee('(S-')
        ->assertSee('Ana Reyes')
        ->assertSee('Lara Mendoza')
        ->assertSee($transaction->transaction_id)
        ->assertSee(route('transactions.show', $transaction), false)
        ->assertSee('9:45 AM')
        ->assertSee('60 minutes')
        ->assertDontSee('No services are in progress right now.');
});

test('every listed service matches its transaction detail', function () {
    foreach (['Maria Santos' => 'Swedish Massage', 'Ana Reyes' => 'Foot Spa', 'Rosa Cruz' => 'Manicure'] as $employee => $service) {
        actRunning([
            'assigned_employee_id' => Employee::factory()->create(['full_name' => $employee])->id,
            'service_id' => Service::factory()->create(['service_name' => $service])->id,
        ], actTransaction(['primary_customer_name' => "Customer of {$employee}"]));
    }

    $listed = actPage()->viewData('ongoing');

    expect($listed)->toHaveCount(3);

    foreach ($listed as $detail) {
        $fresh = TransactionDetail::with('transaction', 'service', 'employee')->find($detail->id);

        expect($detail->service->service_name)->toBe($fresh->service->service_name)
            ->and($detail->employee->full_name)->toBe($fresh->employee->full_name)
            ->and($detail->transaction->primary_customer_name)->toBe($fresh->transaction->primary_customer_name)
            ->and($detail->started_at->equalTo($fresh->started_at))->toBeTrue()
            ->and($detail->duration)->toBe($fresh->duration)
            ->and($fresh->service_status)->toBe(ServiceStatus::InProgress);
    }

    actPage()->assertSee('Maria Santos')->assertSee('Ana Reyes')->assertSee('Rosa Cruz')
        ->assertSee('Customer of Maria Santos')->assertSee('Customer of Rosa Cruz');
});

test('a service with no fixed duration says so', function () {
    actRunning(['duration' => null, 'started_at' => now()->subMinutes(12)]);

    actPage()->assertSee('No fixed duration')->assertSee('Running 12:00');
});

test('the remaining time is the session timers own countdown', function () {
    $line = actRunning(['started_at' => now()->subMinutes(15), 'duration' => 60]);

    $endMs = $line->fresh()->expectedEndAt()->getTimestamp() * 1000;
    $startMs = $line->fresh()->started_at->getTimestamp() * 1000;
    $nowMs = now()->getTimestamp() * 1000;

    expect(SessionClock::describe($line->fresh(), now())['text'])->toBe('45:00 left');

    actPage()
        ->assertSee('45:00 left')
        ->assertSee("end: {$endMs},", false)
        ->assertSee("start: {$startMs},", false)
        ->assertSee("offset: {$nowMs} - Date.now()", false)
        ->assertSee('wire:ignore', false);

    // The session timer page shows exactly the same text for the same service.
    Livewire::actingAs(User::factory()->admin()->create())->test(ActSessionTimer::class)->assertSee('45:00 left');
});

test('time that has run out is shown as overdue like on the session timer', function () {
    actRunning(['started_at' => now()->subMinutes(75), 'duration' => 60]);

    actPage()->assertSee('Overdue by 15:00')->assertSee('1 past expected time');
});

test('the ongoing list is ordered by whichever finishes soonest', function () {
    actRunning(['service_id' => Service::factory()->create(['service_name' => 'Ends At Eleven'])->id, 'started_at' => now()->subMinutes(0), 'duration' => 60]);
    actRunning(['service_id' => Service::factory()->create(['service_name' => 'Ends Soonest'])->id, 'started_at' => now()->subMinutes(40), 'duration' => 30]);
    actRunning(['service_id' => Service::factory()->create(['service_name' => 'No Duration Session'])->id, 'started_at' => now()->subHours(3), 'duration' => null]);
    actRunning(['service_id' => Service::factory()->create(['service_name' => 'Ends Later'])->id, 'started_at' => now()->subMinutes(5), 'duration' => 120]);

    actPage()->assertSeeInOrder(['Ends Soonest', 'Ends At Eleven', 'Ends Later', 'No Duration Session']);
});

test('only the first eight ongoing services are listed, and the page says so', function () {
    foreach (range(1, 10) as $i) {
        actRunning(['service_id' => Service::factory()->create(['service_name' => "Ongoing service {$i}"])->id, 'started_at' => now()->subMinutes($i)]);
    }

    $page = actPage();

    expect($page->viewData('ongoing'))->toHaveCount(8)
        ->and(actCard($page, 'in_progress')['value'])->toBe('10');

    $page->assertSee('Showing the first 8 of 10 ongoing services.')
        ->assertSee('Open the Session Timer')
        ->assertSee(route('sessions.index'), false);

    DB::table('transaction_details')->whereIn('id', TransactionDetail::query()->limit(3)->pluck('id'))->delete();

    actPage()->assertDontSee('Showing the first');
});

test('front desk sees the same activity and no totals', function () {
    $desk = User::factory()->frontDesk()->create();
    $transaction = actTransaction();
    actLine($transaction, ServiceStatus::Pending);
    actRunning([], $transaction);
    actLine($transaction, ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(5)]);

    $page = actPage($desk);

    expect(actCard($page, 'pending')['value'])->toBe('1')
        ->and(actCard($page, 'in_progress')['value'])->toBe('1')
        ->and(actCard($page, 'completed')['value'])->toBe('1')
        ->and($page->viewData('ongoing'))->toHaveCount(1);

    $html = $this->actingAs($desk)->get('/dashboard')->assertOk()->getContent();

    expect($html)->toContain('Currently ongoing')
        ->and($html)->not->toContain('Service income today')
        ->and($html)->not->toContain('Paid expenses today')
        ->and($html)->not->toContain('Financial overview');
});

test('the activity updates when the underlying services change', function () {
    $transaction = actTransaction();
    $line = actLine($transaction, ServiceStatus::Pending);
    $page = actPage();

    expect(actCard($page, 'pending')['value'])->toBe('1')
        ->and(actCard($page, 'in_progress')['value'])->toBe('0');

    $line->forceFill(['service_status' => ServiceStatus::InProgress, 'started_at' => now()])->save();
    $page->call('$refresh');

    expect(actCard($page, 'pending')['value'])->toBe('0')
        ->and(actCard($page, 'in_progress')['value'])->toBe('1')
        ->and($page->viewData('ongoing'))->toHaveCount(1);

    $line->forceFill(['service_status' => ServiceStatus::Completed, 'ended_at' => now()])->save();
    $page->call('$refresh');

    expect(actCard($page, 'in_progress')['value'])->toBe('0')
        ->and(actCard($page, 'completed')['value'])->toBe('1')
        ->and($page->viewData('ongoing'))->toHaveCount(0);

    $line->forceFill(['service_status' => ServiceStatus::Cancelled])->save();
    $page->call('$refresh');

    // Once cancelled, it is no longer a completed service, and it is not counted anywhere.
    expect(actCard($page, 'completed')['value'])->toBe('0')
        ->and(actCard($page, 'pending')['value'])->toBe('0')
        ->and(actCard($page, 'in_progress')['value'])->toBe('0');
});

test('the counts roll over at midnight', function () {
    $this->travelTo(Carbon::parse('2026-12-15 23:50:00'));
    actLine(actTransaction(), ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(5)]);

    $page = actPage();

    expect(actCard($page, 'completed')['value'])->toBe('1');

    $this->travelTo(Carbon::parse('2026-12-16 00:05:00'));
    $page->call('$refresh');

    expect(actCard($page, 'completed')['value'])->toBe('0');
});

test('the stats class can be pointed at another day', function () {
    $this->actingAs(User::factory()->admin()->create());

    $transaction = actTransaction(['transacted_at' => Carbon::parse('2026-11-10 09:00:00')]);
    actLine($transaction, ServiceStatus::Completed, ['started_at' => Carbon::parse('2026-11-10 09:00:00'), 'ended_at' => Carbon::parse('2026-11-10 10:00:00')]);
    actLine($transaction, ServiceStatus::Pending);
    actLine($transaction, ServiceStatus::InProgress, ['started_at' => Carbon::parse('2026-11-10 12:00:00'), 'duration' => 30]);

    $activity = (new DashboardStats(Carbon::parse('2026-11-10 15:00:00')))->activity();

    expect($activity)->toMatchArray([
        'pending' => 1, 'pending_unassigned' => 0, 'in_progress' => 1, 'overdue' => 1, 'completed_today' => 1, 'ongoing_more' => 0,
    ])->and($activity['ongoing'])->toHaveCount(1);
});

test('html in service, employee and customer names is escaped', function () {
    actRunning([
        'assigned_employee_id' => Employee::factory()->create(['full_name' => '<script>alert(1)</script>'])->id,
        'service_id' => Service::factory()->create(['service_name' => '<b onmouseover=alert(2)>Spa</b>'])->id,
    ], actTransaction(['primary_customer_name' => '<img src=x onerror=alert(3)>']));

    actPage()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee('<b onmouseover', false)
        ->assertDontSee('<img src=x', false);
});

test('the activity keeps the same number of queries however many services there are', function () {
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
            $transaction = actTransaction();
            actLine($transaction, ServiceStatus::Pending);
            actRunning([], $transaction);
            actLine($transaction, ServiceStatus::Completed, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(10)]);
        }
    };

    $add(3);
    $small = $countQueries();

    $add(12);

    expect($countQueries())->toBe($small);
});