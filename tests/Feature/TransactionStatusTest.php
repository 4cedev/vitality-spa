<?php

use App\Enums\ServiceStatus;
use App\Livewire\Employees\Index as EmployeeIndex;
use App\Livewire\Transactions\ServiceLines;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function progressLines(User $user, ServiceTransaction $transaction)
{
    return Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $transaction]);
}

function statusLine(ServiceTransaction $transaction, array $overrides = [], ?Employee $employee = null): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage', 'price' => 500])->id,
        'service_price' => 500,
        'assigned_employee_id' => $employee?->id,
    ], $overrides));
}

test('the allowed status moves are exactly the ones in the plan', function () {
    expect(ServiceStatus::Pending->allowedNext())->toBe([ServiceStatus::InProgress, ServiceStatus::Cancelled])
        ->and(ServiceStatus::InProgress->allowedNext())->toBe([ServiceStatus::Completed, ServiceStatus::Cancelled])
        ->and(ServiceStatus::Completed->allowedNext())->toBe([])
        ->and(ServiceStatus::Cancelled->allowedNext())->toBe([]);

    $allowed = [
        'pending' => ['in_progress', 'cancelled'],
        'in_progress' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    foreach (ServiceStatus::cases() as $from) {
        foreach (ServiceStatus::cases() as $to) {
            expect($from->canMoveTo($to))->toBe(in_array($to->value, $allowed[$from->value], true));
        }
    }
});

test('guests cannot change a status', function () {
    $transaction = ServiceTransaction::factory()->create();

    Livewire::test(ServiceLines::class, ['transaction' => $transaction])->assertForbidden();
});

test('both admin and front desk can start a service', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $transaction = ServiceTransaction::factory()->create();
        $line = statusLine($transaction, [], Employee::factory()->create());

        progressLines($user, $transaction)->call('changeStatus', $line->id, 'in_progress');

        expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress);
    }
});

test('starting records the start time and keeps the end time empty', function () {
    $this->travelTo(now()->setTime(10, 0));
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, [], Employee::factory()->create(['full_name' => 'Maria Santos']));

    progressLines($user, $transaction)
        ->call('changeStatus', $line->id, 'in_progress')
        ->assertSee('Swedish Massage started with Maria Santos.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::InProgress)
        ->and($fresh->started_at->format('H:i'))->toBe('10:00')
        ->and($fresh->ended_at)->toBeNull();
});

test('completing records the end time and keeps the start time', function () {
    $this->travelTo(now()->setTime(10, 0));
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, [], Employee::factory()->create());

    $component = progressLines($user, $transaction);
    $component->call('changeStatus', $line->id, 'in_progress');

    $this->travel(65)->minutes();

    $component->call('changeStatus', $line->id, 'completed')
        ->assertSee('Swedish Massage was completed.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Completed)
        ->and($fresh->started_at->format('H:i'))->toBe('10:00')
        ->and($fresh->ended_at->format('H:i'))->toBe('11:05');
});

test('a service cannot be started without an employee', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction);

    progressLines($user, $transaction)
        ->call('changeStatus', $line->id, 'in_progress')
        ->assertSee('Assign an employee before starting this service.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Pending)
        ->and($fresh->started_at)->toBeNull();
});

test('a pending service can be cancelled', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction);

    progressLines($user, $transaction)
        ->call('changeStatus', $line->id, 'cancelled')
        ->assertSee('Swedish Massage was cancelled.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($fresh->started_at)->toBeNull()
        ->and($fresh->ended_at)->toBeNull();
});

test('an in progress service can be cancelled and keeps its start time', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, [], Employee::factory()->create());

    $component = progressLines($user, $transaction);
    $component->call('changeStatus', $line->id, 'in_progress');
    $component->call('changeStatus', $line->id, 'cancelled');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($fresh->started_at)->not->toBeNull()
        ->and($fresh->ended_at)->toBeNull();
});

test('cancelling removes the service from the totals and its commission', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $discounted = statusLine($transaction, ['service_price' => 500, 'discount_amount' => 50]);
    $kept = statusLine($transaction, ['service_price' => 350]);
    $transaction->recalculate();

    expect($transaction->fresh()->total_amount)->toBe('850.00')
        ->and($transaction->fresh()->net_amount)->toBe('800.00');

    progressLines($user, $transaction)->call('changeStatus', $discounted->id, 'cancelled');

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('350.00')
        ->and($fresh->discount_amount)->toBe('0.00')
        ->and($fresh->net_amount)->toBe('350.00')
        ->and($discounted->fresh()->commission)->toBe('0.00')
        ->and($kept->fresh()->commission)->toBe('105.00');
});

test('starting and completing do not change any amounts', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, ['service_price' => 500, 'discount_amount' => 50], Employee::factory()->create());
    $transaction->recalculate();

    $component = progressLines($user, $transaction);
    $component->call('changeStatus', $line->id, 'in_progress');
    $component->call('changeStatus', $line->id, 'completed');

    $fresh = $line->fresh();

    expect($fresh->net_amount)->toBe('450.00')
        ->and($fresh->commission)->toBe('135.00')
        ->and($transaction->fresh()->net_amount)->toBe('450.00');
});

test('invalid status moves are refused and change nothing', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();

    $cases = [
        // [current status, requested status]
        [ServiceStatus::Pending, 'completed'],
        [ServiceStatus::InProgress, 'in_progress'],
        [ServiceStatus::InProgress, 'pending'],
        [ServiceStatus::Completed, 'in_progress'],
        [ServiceStatus::Completed, 'cancelled'],
        [ServiceStatus::Completed, 'pending'],
        [ServiceStatus::Cancelled, 'in_progress'],
        [ServiceStatus::Cancelled, 'completed'],
    ];

    foreach ($cases as [$current, $requested]) {
        $transaction = ServiceTransaction::factory()->create();
        $line = statusLine($transaction, ['service_status' => $current], $employee);

        progressLines($user, $transaction)
            ->call('changeStatus', $line->id, $requested)
            ->assertSee('cannot be changed to');

        expect($line->fresh()->service_status)->toBe($current);
    }
});

test('an unknown status value is rejected', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, [], Employee::factory()->create());

    foreach (['done', '', 'IN_PROGRESS', 'completed; DROP TABLE'] as $bad) {
        progressLines($user, $transaction)
            ->call('changeStatus', $line->id, $bad)
            ->assertSee('Please choose a valid status.');
    }

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('the model refuses an invalid move with a readable message', function () {
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, ['service_status' => ServiceStatus::Completed]);

    expect(fn () => $line->moveTo(ServiceStatus::InProgress))
        ->toThrow(DomainException::class, 'This service is completed, so it cannot be changed to in progress.');
});

test('a paid transaction cannot change service statuses', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create();
    $line = statusLine($transaction, [], Employee::factory()->create());

    progressLines($user, $transaction)
        ->call('changeStatus', $line->id, 'in_progress')
        ->assertSee('This transaction is already paid');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('a line from another transaction cannot be changed from this one', function () {
    $user = User::factory()->frontDesk()->create();
    $mine = ServiceTransaction::factory()->create();
    $theirs = ServiceTransaction::factory()->create();
    $theirLine = statusLine($theirs, [], Employee::factory()->create());

    progressLines($user, $mine)
        ->call('changeStatus', $theirLine->id, 'in_progress')
        ->assertSee('That service entry no longer exists.');

    expect($theirLine->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('services in one transaction progress independently', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['number_of_customers' => 3]);
    $first = statusLine($transaction, [], Employee::factory()->create());
    $second = statusLine($transaction, [], Employee::factory()->create());
    $third = statusLine($transaction, [], Employee::factory()->create());
    $fourth = statusLine($transaction);

    $component = progressLines($user, $transaction);
    $component->call('changeStatus', $first->id, 'in_progress');
    $component->call('changeStatus', $first->id, 'completed');
    $component->call('changeStatus', $second->id, 'in_progress');
    $component->call('changeStatus', $third->id, 'cancelled');

    expect($first->fresh()->service_status)->toBe(ServiceStatus::Completed)
        ->and($second->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($third->fresh()->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($fourth->fresh()->service_status)->toBe(ServiceStatus::Pending);
});

test('an employee is released from the open services block once the service is done', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = statusLine($transaction, [], $employee);

    $lines = progressLines($admin, $transaction);
    $lines->call('changeStatus', $line->id, 'in_progress');

    Livewire::actingAs($admin)->test(EmployeeIndex::class)
        ->call('toggleActive', $employee->id)
        ->assertSee('cannot be deactivated');

    expect($employee->fresh()->is_active)->toBeTrue();

    $lines->call('changeStatus', $line->id, 'completed');

    Livewire::actingAs($admin)->test(EmployeeIndex::class)->call('toggleActive', $employee->id);

    expect($employee->fresh()->is_active)->toBeFalse();
});

test('a pending line shows start, cancel and remove buttons', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    statusLine($transaction, [], Employee::factory()->create());

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Start')
        ->assertSee('Cancel service')
        ->assertSee('Remove')
        ->assertDontSee('Mark Swedish Massage as completed');
});

test('an in progress line shows complete and cancel but not remove, and its start time', function () {
    $this->travelTo(now()->setTime(10, 0));
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    statusLine($transaction, [
        'service_status' => ServiceStatus::InProgress,
        'started_at' => now(),
    ], Employee::factory()->create());

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('In Progress')
        ->assertSee('Started 10:00 AM')
        ->assertSee('Complete')
        ->assertSee('Cancel service')
        ->assertDontSee('Remove');
});

test('a completed line shows its times and length and has no action buttons', function () {
    $this->travelTo(now()->setTime(12, 0));
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    statusLine($transaction, [
        'service_status' => ServiceStatus::Completed,
        'started_at' => now()->setTime(10, 0),
        'ended_at' => now()->setTime(11, 5),
    ], Employee::factory()->create());

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Completed')
        ->assertSee('10:00 AM')
        ->assertSee('11:05 AM')
        ->assertSee('65 min')
        ->assertDontSee('Cancel service')
        ->assertDontSee('Remove');
});

test('a cancelled line has no action buttons and shows no net amount', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    statusLine($transaction, ['service_status' => ServiceStatus::Cancelled]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Cancelled')
        ->assertDontSee('Cancel service')
        ->assertDontSee('Remove')
        ->assertDontSee('Start');
});

test('the page counts services by status', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    statusLine($transaction);
    statusLine($transaction);
    statusLine($transaction, ['service_status' => ServiceStatus::InProgress, 'started_at' => now()], $employee);
    statusLine($transaction, ['service_status' => ServiceStatus::Completed, 'started_at' => now()->subHour(), 'ended_at' => now()], $employee);
    statusLine($transaction, ['service_status' => ServiceStatus::Cancelled]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('2 pending')
        ->assertSee('1 in progress')
        ->assertSee('1 completed')
        ->assertSee('1 cancelled');
});

test('a paid transaction shows no status buttons', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create(['created_by' => $user->id]);
    statusLine($transaction, [], Employee::factory()->create());

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertDontSee('Start')
        ->assertDontSee('Cancel service');
});