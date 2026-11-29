<?php

use App\Actions\ChangeServiceStatus;
use App\Enums\ServiceStatus;
use App\Livewire\SessionTimer\Index as SessionBoard;
use App\Livewire\Transactions\ServiceLines;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function startableLine(array $lineOverrides = [], bool $assigned = true, array $transaction = []): TransactionDetail
{
    $tx = ServiceTransaction::factory()->create(array_merge(['primary_customer_name' => 'Lara Mendoza'], $transaction));

    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $tx->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage'])->id,
        'assigned_employee_id' => $assigned ? Employee::factory()->create(['full_name' => 'Maria Santos'])->id : null,
        'duration' => 60,
    ], $lineOverrides));
}

function timerBoard(User $user)
{
    return Livewire::actingAs($user)->test(SessionBoard::class);
}

test('guests cannot start services', function () {
    Livewire::test(SessionBoard::class)->assertForbidden();
});

test('both admin and front desk can start a service', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $line = startableLine();

        timerBoard($user)->call('startService', $line->id)->assertHasNoErrors();

        expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress);
    }
});

test('starting records the actual start time and changes the status', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $line = startableLine();

    timerBoard($user)
        ->call('startService', $line->id)
        ->assertSee('Swedish Massage started with Maria Santos.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::InProgress)
        ->and($fresh->started_at->format('H:i:s'))->toBe('10:00:00')
        ->and($fresh->ended_at)->toBeNull();
});

test('a started service leaves pending and appears in active services', function () {
    $user = User::factory()->frontDesk()->create();
    $line = startableLine();

    timerBoard($user)
        ->assertViewHas('pending', fn ($rows) => $rows->pluck('id')->all() === [$line->id])
        ->assertViewHas('active', fn ($rows) => $rows->isEmpty())
        ->call('startService', $line->id)
        ->assertViewHas('pending', fn ($rows) => $rows->isEmpty())
        ->assertViewHas('active', fn ($rows) => $rows->pluck('id')->all() === [$line->id])
        ->assertSee('0 pending')
        ->assertSee('1 in progress');
});

test('starting one service leaves the others untouched', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $employee = Employee::factory()->create();
    [$first, $second] = [
        TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id, 'assigned_employee_id' => $employee->id]),
        TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id, 'assigned_employee_id' => $employee->id]),
    ];

    timerBoard($user)->call('startService', $first->id);

    expect($first->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($second->fresh()->service_status)->toBe(ServiceStatus::Pending)
        ->and($second->fresh()->started_at)->toBeNull();
});

test('a service without an assigned employee cannot be started', function () {
    $user = User::factory()->frontDesk()->create();
    $line = startableLine(assigned: false);

    timerBoard($user)
        ->call('startService', $line->id)
        ->assertSee('Assign an employee before starting this service.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Pending)
        ->and($fresh->started_at)->toBeNull();
});

test('a service that has already started cannot be started again', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $line = startableLine();
    $page = timerBoard($user);

    $page->call('startService', $line->id)->assertSee('started with');
    $firstStart = $line->fresh()->started_at;

    $this->travel(10)->minutes();

    $page->call('startService', $line->id)->assertSee('cannot be changed to');

    expect($line->fresh()->started_at->equalTo($firstStart))->toBeTrue();
});

test('completed and cancelled services cannot be started', function () {
    $user = User::factory()->frontDesk()->create();
    $done = startableLine(['service_status' => ServiceStatus::Completed, 'started_at' => now()->subHour(), 'ended_at' => now()]);
    $cancelled = startableLine(['service_status' => ServiceStatus::Cancelled]);

    timerBoard($user)->call('startService', $done->id)->assertSee('cannot be changed to');
    timerBoard($user)->call('startService', $cancelled->id)->assertSee('cannot be changed to');

    expect($done->fresh()->service_status)->toBe(ServiceStatus::Completed)
        ->and($cancelled->fresh()->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($cancelled->fresh()->started_at)->toBeNull();
});

test('a service in a paid transaction cannot be started', function () {
    $user = User::factory()->frontDesk()->create();
    $line = startableLine(transaction: ['payment_status' => 'paid', 'paid_at' => now()]);

    timerBoard($user)
        ->call('startService', $line->id)
        ->assertSee('This transaction is already paid');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('a service that no longer exists gives a clear message', function () {
    $user = User::factory()->frontDesk()->create();

    timerBoard($user)->call('startService', 99999)->assertSee('That service entry no longer exists.');
});

test('the timer uses the duration saved on the line, not the catalog duration', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $service = Service::factory()->create(['service_name' => 'Swedish Massage', 'duration' => 60]);
    $line = startableLine(['service_id' => $service->id, 'duration' => 60]);

    // The catalog changes before the service starts.
    $service->update(['duration' => 120]);

    $page = timerBoard($user);
    $page->call('startService', $line->id);

    $this->travelTo(now()->setTime(10, 15, 0));

    $page->call('$refresh')
        ->assertSee('60 minutes')
        ->assertSee('Ends about 11:00 AM')
        ->assertSee('00:45:00 left')
        ->assertDontSee('120 minutes');

    expect($line->fresh()->duration)->toBe(60)
        ->and($line->fresh()->expectedEndAt()->format('H:i'))->toBe('11:00');
});

test('a line whose saved duration differs from the catalog keeps its own', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $service = Service::factory()->create(['service_name' => 'Swedish Massage', 'duration' => 90]);
    $line = startableLine(['service_id' => $service->id, 'duration' => 45]);

    $page = timerBoard($user);
    $page->call('startService', $line->id);

    $this->travelTo(now()->setTime(10, 5, 0));

    $page->call('$refresh')->assertSee('45 minutes')->assertSee('00:40:00 left');
});

test('a service with no fixed duration starts and shows elapsed time', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $line = startableLine(['duration' => null]);

    $page = timerBoard($user);
    $page->call('startService', $line->id);

    $this->travelTo(now()->setTime(10, 7, 0));

    $page->call('$refresh')->assertSee('No fixed duration')->assertSee('Running 00:07:00');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress);
});

test('starting does not change any amounts', function () {
    $user = User::factory()->frontDesk()->create();
    $line = startableLine(['service_price' => 500, 'discount_amount' => 50]);
    $line->transaction->recalculate();

    timerBoard($user)->call('startService', $line->id);

    expect($line->fresh()->net_amount)->toBe('450.00')
        ->and($line->fresh()->commission)->toBe('135.00')
        ->and($line->transaction->fresh()->net_amount)->toBe('450.00');
});

test('the transaction page and the session timer start a service in the same way', function () {
    $user = User::factory()->frontDesk()->create();
    $fromTimer = startableLine();
    $fromTransaction = startableLine();

    timerBoard($user)->call('startService', $fromTimer->id);

    Livewire::actingAs($user)
        ->test(ServiceLines::class, ['transaction' => $fromTransaction->transaction])
        ->call('changeStatus', $fromTransaction->id, 'in_progress');

    foreach ([$fromTimer, $fromTransaction] as $line) {
        expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress)
            ->and($line->fresh()->started_at)->not->toBeNull();
    }
});

test('both screens refuse an unassigned service with the same message', function () {
    $user = User::factory()->frontDesk()->create();
    $line = startableLine(assigned: false);

    timerBoard($user)->call('startService', $line->id)
        ->assertSee('Assign an employee before starting this service.');

    Livewire::actingAs($user)
        ->test(ServiceLines::class, ['transaction' => $line->transaction])
        ->call('changeStatus', $line->id, 'in_progress')
        ->assertSee('Assign an employee before starting this service.');
});

test('the shared action reports each outcome', function () {
    $action = app(ChangeServiceStatus::class);
    $line = startableLine();

    [$outcome, $detail] = $action->handle($line->service_transaction_id, $line->id, ServiceStatus::InProgress);
    expect($outcome)->toBe('changed')->and($detail->service_status)->toBe(ServiceStatus::InProgress);

    [$outcome, , $message] = $action->handle($line->service_transaction_id, $line->id, ServiceStatus::InProgress);
    expect($outcome)->toBe('refused')->and($message)->toContain('cannot be changed to');

    [$outcome] = $action->handle($line->service_transaction_id, 99999, ServiceStatus::InProgress);
    expect($outcome)->toBe('missing');

    [$outcome] = $action->handle(99999, $line->id, ServiceStatus::InProgress);
    expect($outcome)->toBe('missing');

    $other = startableLine();
    [$outcome] = $action->handle($line->service_transaction_id, $other->id, ServiceStatus::InProgress);
    expect($outcome)->toBe('missing')
        ->and($other->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('unassigned pending rows show a hint and assigned rows do not', function () {
    $user = User::factory()->frontDesk()->create();
    startableLine();

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Start Service')
        ->assertDontSee('Assign an employee first');

    startableLine(assigned: false);

    $this->actingAs($user)->get('/session-timer')->assertSee('Assign an employee first');
});