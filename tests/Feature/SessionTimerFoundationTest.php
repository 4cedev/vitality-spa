<?php

use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function timerLine(array $overrides = []): TransactionDetail
{
    return TransactionDetail::factory()->create($overrides);
}

function assignedEmployeeId(): int
{
    return Employee::factory()->create()->id;
}

test('transaction_details has the columns the timer needs', function () {
    $columns = collect(Schema::getColumns('transaction_details'))->keyBy('name');

    $expected = [
        'service_transaction_id' => false,
        'service_id' => false,
        'assigned_employee_id' => true,
        'duration' => true,
        'service_status' => false,
        'started_at' => true,
        'ended_at' => true,
    ];

    foreach ($expected as $name => $nullable) {
        expect($columns->has($name))->toBeTrue()
            ->and((bool) $columns[$name]['nullable'])->toBe($nullable);
    }

    foreach (['started_at', 'ended_at'] as $name) {
        expect(in_array($columns[$name]['type_name'], ['datetime', 'timestamp'], true))->toBeTrue();
    }
});

test('the status column is indexed', function () {
    $indexed = collect(Schema::getIndexes('transaction_details'))
        ->contains(fn ($index) => $index['columns'] === ['service_status']);

    expect($indexed)->toBeTrue();
});

test('all four statuses the timer relies on exist', function () {
    expect(collect(ServiceStatus::cases())->map->value->all())
        ->toBe(['pending', 'in_progress', 'completed', 'cancelled']);
});

test('a transaction, its services, employees and customer are all reachable', function () {
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $service = Service::factory()->create(['service_name' => 'Swedish Massage']);
    $transaction = ServiceTransaction::factory()->create(['primary_customer_name' => 'Lara Mendoza']);
    $detail = timerLine([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
        'assigned_employee_id' => $employee->id,
    ]);

    $found = TransactionDetail::with('transaction', 'service', 'employee')->find($detail->id);

    expect($found->transaction->primary_customer_name)->toBe('Lara Mendoza')
        ->and($found->service->service_name)->toBe('Swedish Massage')
        ->and($found->employee->full_name)->toBe('Maria Santos')
        ->and($transaction->details)->toHaveCount(1);
});

test('a new service starts pending with no times', function () {
    $line = timerLine();

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Pending)
        ->and($fresh->started_at)->toBeNull()
        ->and($fresh->ended_at)->toBeNull();
});

test('a service can be started and completed and its real times are recorded', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $line = timerLine(['assigned_employee_id' => assignedEmployeeId()]);

    $line->moveTo(ServiceStatus::InProgress);

    expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($line->fresh()->started_at->format('H:i:s'))->toBe('10:00:00')
        ->and($line->fresh()->ended_at)->toBeNull();

    $this->travelTo(now()->setTime(10, 52, 30));
    $line->moveTo(ServiceStatus::Completed);

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Completed)
        ->and($fresh->started_at->format('H:i:s'))->toBe('10:00:00')
        ->and($fresh->ended_at->format('H:i:s'))->toBe('10:52:30')
        ->and($fresh->ended_at->getTimestamp() - $fresh->started_at->getTimestamp())->toBe(3150);
});

test('the expected end and remaining time come from the saved duration', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $line = timerLine(['assigned_employee_id' => assignedEmployeeId(), 'duration' => 60]);
    $line->moveTo(ServiceStatus::InProgress);

    expect($line->hasTimer())->toBeTrue()
        ->and($line->expectedEndAt()->format('H:i:s'))->toBe('11:00:00')
        ->and($line->remainingSeconds())->toBe(3600)
        ->and($line->isOverdue())->toBeFalse();

    $this->travelTo(now()->setTime(10, 30, 0));
    expect($line->remainingSeconds())->toBe(1800);

    $this->travelTo(now()->setTime(10, 59, 59));
    expect($line->remainingSeconds())->toBe(1)->and($line->isOverdue())->toBeFalse();

    $this->travelTo(now()->setTime(11, 0, 0));
    expect($line->remainingSeconds())->toBe(0)->and($line->isOverdue())->toBeFalse();

    $this->travelTo(now()->setTime(11, 5, 0));
    expect($line->remainingSeconds())->toBe(-300)->and($line->isOverdue())->toBeTrue();
});

test('a service that has not started has no expected end', function () {
    $line = timerLine(['duration' => 60]);

    expect($line->hasTimer())->toBeTrue()
        ->and($line->expectedEndAt())->toBeNull()
        ->and($line->remainingSeconds())->toBeNull()
        ->and($line->isOverdue())->toBeFalse();
});

test('a service without a fixed duration has no countdown but can still be started', function () {
    $line = timerLine(['assigned_employee_id' => assignedEmployeeId(), 'duration' => null]);

    $line->moveTo(ServiceStatus::InProgress);

    expect($line->hasTimer())->toBeFalse()
        ->and($line->expectedEndAt())->toBeNull()
        ->and($line->remainingSeconds())->toBeNull()
        ->and($line->isOverdue())->toBeFalse()
        ->and($line->fresh()->started_at)->not->toBeNull();
});

test('the timer uses the duration saved on the line, not the services current duration', function () {
    $service = Service::factory()->create(['duration' => 60]);
    $line = timerLine([
        'service_id' => $service->id,
        'duration' => 60,
        'assigned_employee_id' => assignedEmployeeId(),
    ]);

    $service->update(['duration' => 120]);
    $line->moveTo(ServiceStatus::InProgress);

    expect($line->fresh()->duration)->toBe(60)
        ->and($line->expectedEndAt()->getTimestamp() - $line->started_at->getTimestamp())->toBe(3600);
});

test('a service cannot start without an employee, so it never gets a start time', function () {
    $line = timerLine();

    expect(fn () => $line->moveTo(ServiceStatus::InProgress))
        ->toThrow(DomainException::class, 'Assign an employee before starting this service.');

    expect($line->fresh()->started_at)->toBeNull();
});

test('the scopes pick out pending and in progress services', function () {
    $employeeId = assignedEmployeeId();
    $pending = timerLine();
    $running = timerLine(['service_status' => ServiceStatus::InProgress, 'started_at' => now(), 'assigned_employee_id' => $employeeId]);
    timerLine(['service_status' => ServiceStatus::Completed, 'started_at' => now()->subHour(), 'ended_at' => now(), 'assigned_employee_id' => $employeeId]);
    timerLine(['service_status' => ServiceStatus::Cancelled]);

    expect(TransactionDetail::pending()->pluck('id')->all())->toBe([$pending->id])
        ->and(TransactionDetail::inProgress()->pluck('id')->all())->toBe([$running->id]);
});

test('the verify command passes on a healthy database', function () {
    $employeeId = assignedEmployeeId();
    timerLine();
    timerLine(['service_status' => ServiceStatus::InProgress, 'started_at' => now(), 'assigned_employee_id' => $employeeId]);
    timerLine(['service_status' => ServiceStatus::Completed, 'started_at' => now()->subHour(), 'ended_at' => now(), 'assigned_employee_id' => $employeeId]);

    $this->artisan('timer:verify')
        ->expectsOutputToContain('service_status is indexed')
        ->assertSuccessful();
});

test('the verify command reports inconsistent data', function () {
    timerLine(['service_status' => ServiceStatus::InProgress, 'started_at' => null, 'assigned_employee_id' => null]);

    $this->artisan('timer:verify')
        ->expectsOutputToContain('In-progress services with no start time')
        ->assertFailed();
});