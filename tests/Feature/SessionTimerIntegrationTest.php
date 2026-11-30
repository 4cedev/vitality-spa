<?php

use App\Enums\ServiceStatus;
use App\Livewire\Employees\Index as FlowEmployees;
use App\Livewire\SessionTimer\Index as FlowBoard;
use App\Livewire\Transactions\Create as FlowCreateTransaction;
use App\Livewire\Transactions\Payment as FlowPayment;
use App\Livewire\Transactions\ServiceLines as FlowLines;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function flowBoard(User $user)
{
    return Livewire::actingAs($user)->test(FlowBoard::class);
}

function flowLine(ServiceStatus $status, array $extra = [], array $transaction = []): TransactionDetail
{
    $tx = ServiceTransaction::factory()->create(array_merge(['primary_customer_name' => 'Lara Mendoza'], $transaction));

    $times = match ($status) {
        ServiceStatus::InProgress => ['started_at' => Carbon::parse('2026-11-30 10:00:00')],
        ServiceStatus::Completed => ['started_at' => Carbon::parse('2026-11-30 10:00:00'), 'ended_at' => Carbon::parse('2026-11-30 10:50:00')],
        default => [],
    };

    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $tx->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage'])->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'duration' => 60,
        'service_status' => $status,
    ], $times, $extra));
}

test('the whole session timer workflow works with the transaction module', function () {
    $this->travelTo(Carbon::parse('2026-11-30 09:30:00'));

    $frontDesk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);
    $massage = Service::factory()->create(['service_name' => 'Swedish Massage', 'duration' => 60, 'price' => 500]);
    $spa = Service::factory()->create(['service_name' => 'Foot Spa', 'duration' => 45, 'price' => 350]);
    $consult = Service::factory()->create(['service_name' => 'Consultation', 'duration' => null, 'price' => 250]);

    // 1. The front desk starts a group transaction and adds three services.
    Livewire::actingAs($frontDesk)->test(FlowCreateTransaction::class)
        ->set('transaction_type', 'walk_in')
        ->set('primary_customer_name', 'Lara Mendoza')
        ->set('number_of_customers', '3')
        ->set('service_location', 'hotel_service')
        ->call('save')
        ->assertHasNoErrors();

    $transaction = ServiceTransaction::first();
    $lines = Livewire::actingAs($frontDesk)->test(FlowLines::class, ['transaction' => $transaction]);

    foreach ([$massage, $spa, $consult] as $service) {
        $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');
    }

    [$first, $second, $third] = $transaction->details()->get()->all();

    $lines->call('assignEmployee', $first->id, (string) $maria->id);
    $lines->call('assignEmployee', $second->id, (string) $ana->id);

    // 2. The Session Timer lists all three as pending with the right information.
    flowBoard($admin)
        ->assertSee('3 pending')
        ->assertSee('0 in progress')
        ->assertSee('ST-0001')
        ->assertSee('Lara Mendoza')
        ->assertSee('Swedish Massage')
        ->assertSee('Foot Spa')
        ->assertSee('Consultation')
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes')
        ->assertSee('Hotel Service')
        ->assertSee('Assign an employee first')
        ->assertViewHas('active', fn ($rows) => $rows->isEmpty());

    // 3. A service with no employee cannot be started.
    flowBoard($frontDesk)
        ->call('startService', $third->id)
        ->assertSee('Assign an employee before starting this service.');

    expect($third->fresh()->service_status)->toBe(ServiceStatus::Pending);

    // 4. Two services start ten minutes apart.
    $board = flowBoard($frontDesk);
    $board->call('startService', $first->id)->assertSee('Swedish Massage started with Maria Santos.');

    $this->travelTo(Carbon::parse('2026-11-30 09:40:00'));
    $board->call('startService', $second->id)->assertSee('Foot Spa started with Ana Reyes.');

    // 5. Countdowns are exact, ordered by who finishes first, and survive a refresh.
    $this->travelTo(Carbon::parse('2026-11-30 09:50:00'));

    flowBoard($admin)
        ->assertSee('40:00 left')   // massage: started 9:30, ends 10:30
        ->assertSee('35:00 left')   // foot spa: started 9:40, ends 10:25
        ->assertSee('2 in progress')
        ->assertSee('1 pending')
        ->assertSeeInOrder(['Foot Spa', 'Swedish Massage']);

    $this->actingAs($admin)->get('/session-timer')
        ->assertOk()
        ->assertSee('40:00 left')
        ->assertSee('35:00 left')
        ->assertDontSee('60:00 left')
        ->assertDontSee('45:00 left');

    // 6. An employee with a running service cannot be deactivated.
    Livewire::actingAs($admin)->test(FlowEmployees::class)
        ->call('toggleActive', $maria->id)
        ->assertSee('cannot be deactivated');

    expect($maria->fresh()->is_active)->toBeTrue();

    // 7. A third service starts, with an employee who is already busy on another one.
    $this->travelTo(Carbon::parse('2026-11-30 09:55:00'));
    $lines->call('assignEmployee', $third->id, (string) $maria->id);
    flowBoard($frontDesk)->call('startService', $third->id)->assertSee('Consultation started with Maria Santos.');

    $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));

    flowBoard($admin)
        ->assertSee('3 in progress')
        ->assertSee('0 pending')
        ->assertSee('30:00 left')
        ->assertSee('25:00 left')
        ->assertSee('Running 05:00')
        ->assertDontSee('past expected time');

    // 8. The foot spa finishes early.
    $this->travelTo(Carbon::parse('2026-11-30 10:10:00'));
    flowBoard($frontDesk)
        ->call('completeService', $second->id)
        ->assertSee('Foot Spa was completed. Took 30 minutes. 15 minutes earlier than planned.');

    // 9. The massage runs late.
    $this->travelTo(Carbon::parse('2026-11-30 10:40:00'));
    flowBoard($admin)->assertSee('Overdue by 10:00')->assertSee('1 past expected time');

    flowBoard($frontDesk)
        ->call('completeService', $first->id)
        ->assertSee('Swedish Massage was completed. Took 70 minutes. 10 minutes later than planned.');

    // 10. The consultation is cancelled from the transaction page.
    $lines->call('changeStatus', $third->id, 'cancelled');

    flowBoard($admin)
        ->assertSee('0 in progress')
        ->assertSee('0 pending')
        ->assertViewHas('active', fn ($rows) => $rows->isEmpty())
        ->assertViewHas('pending', fn ($rows) => $rows->isEmpty());

    // 11. The real start and end times were saved, and the cancelled service has none.
    $massageLine = $first->fresh();
    $spaLine = $second->fresh();
    $consultLine = $third->fresh();

    expect($massageLine->service_status)->toBe(ServiceStatus::Completed)
        ->and($massageLine->started_at->format('H:i'))->toBe('09:30')
        ->and($massageLine->ended_at->format('H:i'))->toBe('10:40')
        ->and($spaLine->service_status)->toBe(ServiceStatus::Completed)
        ->and($spaLine->started_at->format('H:i'))->toBe('09:40')
        ->and($spaLine->ended_at->format('H:i'))->toBe('10:10')
        ->and($consultLine->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($consultLine->started_at->format('H:i'))->toBe('09:55')
        ->and($consultLine->ended_at)->toBeNull();

    // 12. The timer did not change any amounts. The cancelled service left the totals.
    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('850.00')
        ->and($fresh->net_amount)->toBe('850.00')
        ->and($massageLine->commission)->toBe('150.00')
        ->and($spaLine->commission)->toBe('105.00')
        ->and($consultLine->commission)->toBe('0.00');

    // 13. The transaction is now ready for payment, and is paid.
    expect($fresh->paymentBlocker())->toBeNull();

    $this->travelTo(Carbon::parse('2026-11-30 10:45:00'));

    Livewire::actingAs($frontDesk)->test(FlowPayment::class, ['transaction' => $fresh])
        ->assertSee('Record payment of ₱850.00')
        ->call('markPaid', '850.00')
        ->assertHasNoErrors();

    // 14. Every screen agrees.
    flowBoard($admin)->assertViewHas('active', fn ($rows) => $rows->isEmpty());

    $this->actingAs($admin)->get('/transactions')
        ->assertSee('ST-0001')
        ->assertSee('Lara Mendoza')
        ->assertSee('₱850.00')
        ->assertSee('Paid');

    $this->actingAs($admin)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('9:30 AM')
        ->assertSee('10:40 AM')
        ->assertSee('70 min')
        ->assertSee('9:40 AM')
        ->assertSee('10:10 AM')
        ->assertSee('30 min')
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes')
        ->assertSee('Completed')
        ->assertSee('Cancelled')
        ->assertSee('Paid on');

    // 15. Employees are free again, and the consistency check is clean.
    Livewire::actingAs($admin)->test(FlowEmployees::class)->call('toggleActive', $maria->id);

    expect($maria->fresh()->is_active)->toBeFalse();

    $this->artisan('timer:verify')->assertSuccessful();
});

test('several sessions run at the same time, each with its own countdown', function () {
    $this->travelTo(Carbon::parse('2026-11-30 11:00:00'));
    $user = User::factory()->frontDesk()->create();

    flowLine(ServiceStatus::InProgress, ['duration' => 30, 'started_at' => Carbon::parse('2026-11-30 10:50:00')]);
    flowLine(ServiceStatus::InProgress, ['duration' => 60, 'started_at' => Carbon::parse('2026-11-30 10:30:00')]);
    flowLine(ServiceStatus::InProgress, ['duration' => 90, 'started_at' => Carbon::parse('2026-11-30 10:45:00')]);
    flowLine(ServiceStatus::InProgress, ['duration' => null, 'started_at' => Carbon::parse('2026-11-30 10:40:00')]);

    flowBoard($user)
        ->assertSee('4 in progress')
        ->assertSee('20:00 left')
        ->assertSee('30:00 left')
        ->assertSee('75:00 left')
        ->assertSee('Running 20:00')
        ->assertDontSee('past expected time');
});

test('one employee can run two sessions at the same time', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);

    $first = flowLine(ServiceStatus::Pending, ['assigned_employee_id' => $maria->id]);
    $second = flowLine(ServiceStatus::Pending, ['assigned_employee_id' => $maria->id]);

    $board = flowBoard($user);
    $board->call('startService', $first->id);
    $board->call('startService', $second->id);

    expect($first->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($second->fresh()->service_status)->toBe(ServiceStatus::InProgress);
});

test('reopening the page continues the countdown instead of restarting it', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    $line = flowLine(ServiceStatus::Pending, ['duration' => 60]);

    flowBoard($user)->call('startService', $line->id);

    foreach (['14:20:00' => '40:00 left', '14:21:30' => '38:30 left', '14:59:59' => '00:01 left'] as $time => $expected) {
        $this->travelTo(Carbon::parse("2026-11-30 {$time}"));

        flowBoard($user)->assertSee($expected);
        $this->actingAs($user)->get('/session-timer')->assertSee($expected)->assertDontSee('60:00 left');
    }

    $this->travelTo(Carbon::parse('2026-11-30 15:00:00'));
    $this->actingAs($user)->get('/session-timer')->assertSee('Time is up');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress);
});

test('only the legal action works on each status', function () {
    $user = User::factory()->frontDesk()->create();

    $cases = [
        // [status, action, status afterwards]
        ['pending', 'startService', 'in_progress'],
        ['pending', 'completeService', 'pending'],
        ['in_progress', 'startService', 'in_progress'],
        ['in_progress', 'completeService', 'completed'],
        ['completed', 'startService', 'completed'],
        ['completed', 'completeService', 'completed'],
        ['cancelled', 'startService', 'cancelled'],
        ['cancelled', 'completeService', 'cancelled'],
    ];

    foreach ($cases as [$status, $action, $expected]) {
        $line = flowLine(ServiceStatus::from($status));
        $endedBefore = $line->fresh()->ended_at?->getTimestamp();
        $startedBefore = $line->fresh()->started_at?->getTimestamp();

        flowBoard($user)->call($action, $line->id);

        $after = $line->fresh();

        expect($after->service_status->value)->toBe($expected);

        // A refused action must never touch the saved times.
        if ($expected === $status) {
            expect($after->ended_at?->getTimestamp())->toBe($endedBefore)
                ->and($after->started_at?->getTimestamp())->toBe($startedBefore);
        }
    }
});

test('actions on a service that was removed give a clear message and change nothing', function () {
    $user = User::factory()->frontDesk()->create();
    $line = flowLine(ServiceStatus::Pending);
    $other = flowLine(ServiceStatus::Pending);
    $id = $line->id;

    $line->delete();

    flowBoard($user)->call('startService', $id)->assertSee('That service entry no longer exists.');
    flowBoard($user)->call('completeService', $id)->assertSee('That service entry no longer exists.');

    expect($other->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('starting and completing in one transaction never touches another transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $mine = flowLine(ServiceStatus::Pending, ['service_price' => 500]);
    $theirs = flowLine(ServiceStatus::Pending, ['service_price' => 300]);
    $mine->transaction->recalculate();
    $theirs->transaction->recalculate();

    $board = flowBoard($user);
    $board->call('startService', $mine->id);
    $board->call('completeService', $mine->id);

    $untouched = $theirs->fresh();

    expect($untouched->service_status)->toBe(ServiceStatus::Pending)
        ->and($untouched->started_at)->toBeNull()
        ->and($theirs->transaction->fresh()->net_amount)->toBe('300.00')
        ->and($mine->transaction->fresh()->net_amount)->toBe('500.00');
});

test('a service cancelled from the transaction page leaves both timer lists', function () {
    $user = User::factory()->frontDesk()->create();
    $pending = flowLine(ServiceStatus::Pending);
    $running = flowLine(ServiceStatus::InProgress);

    foreach ([$pending, $running] as $line) {
        Livewire::actingAs($user)
            ->test(FlowLines::class, ['transaction' => $line->transaction])
            ->call('changeStatus', $line->id, 'cancelled');
    }

    flowBoard($user)
        ->assertViewHas('pending', fn ($rows) => $rows->isEmpty())
        ->assertViewHas('active', fn ($rows) => $rows->isEmpty())
        ->assertSee('0 pending')
        ->assertSee('0 in progress');
});

test('an employee is blocked from deactivation while running a service and freed once it is done', function () {
    $admin = User::factory()->admin()->create();
    $line = flowLine(ServiceStatus::Pending);
    $employee = $line->employee;
    $board = flowBoard($admin);

    $board->call('startService', $line->id);

    Livewire::actingAs($admin)->test(FlowEmployees::class)->call('toggleActive', $employee->id);
    expect($employee->fresh()->is_active)->toBeTrue();

    $board->call('completeService', $line->id);

    Livewire::actingAs($admin)->test(FlowEmployees::class)->call('toggleActive', $employee->id);
    expect($employee->fresh()->is_active)->toBeFalse();
});

test('the page runs the same number of queries however many services are listed', function () {
    $user = User::factory()->frontDesk()->create();

    $makeRows = function (int $count) {
        TransactionDetail::factory()->count($count)->assignedTo()->create();
        TransactionDetail::factory()->count($count)->assignedTo()->inProgress()->create();
    };

    $countQueries = function () use ($user) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get('/session-timer')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    $makeRows(3);
    $small = $countQueries();

    $makeRows(30);
    $large = $countQueries();

    expect($large)->toBe($small);
});

test('both roles can use every timer action', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $line = flowLine(ServiceStatus::Pending);
        $board = flowBoard($user);

        $board->call('startService', $line->id)->assertHasNoErrors();
        $board->call('completeService', $line->id)->assertHasNoErrors();

        expect($line->fresh()->service_status)->toBe(ServiceStatus::Completed);
    }
});

test('guests cannot reach the session timer at all', function () {
    $this->get('/session-timer')->assertRedirect('/login');
    Livewire::test(FlowBoard::class)->assertForbidden();
});

test('the sidebar link to the session timer is active', function () {
    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')
        ->assertSee(route('sessions.index'), false);
});

test('an unassigned pending row links to its transaction to assign an employee', function () {
    $user = User::factory()->frontDesk()->create();
    $line = flowLine(ServiceStatus::Pending, ['assigned_employee_id' => null]);

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Assign an employee first')
        ->assertSee(route('transactions.show', $line->transaction), false);
});

test('the consistency check flags a paid transaction that still has unfinished services', function () {
    $paid = ServiceTransaction::factory()->paid()->create();
    TransactionDetail::factory()->create(['service_transaction_id' => $paid->id]);

    $this->artisan('timer:verify')
        ->expectsOutputToContain('Paid transactions that still have pending or in-progress services')
        ->assertFailed();
});