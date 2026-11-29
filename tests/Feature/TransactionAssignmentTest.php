<?php

use App\Enums\ServiceStatus;
use App\Livewire\Employees\Index as EmployeeIndex;
use App\Livewire\Employees\StatusToggle;
use App\Livewire\Transactions\ServiceLines;
use App\Models\Employee;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function assignmentLines(User $user, ServiceTransaction $transaction)
{
    return Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $transaction]);
}

function pendingLine(ServiceTransaction $transaction, array $overrides = []): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge(['service_transaction_id' => $transaction->id], $overrides));
}

test('guests cannot assign employees', function () {
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction);

    Livewire::test(ServiceLines::class, ['transaction' => $transaction])
        ->assertForbidden();
});

test('both admin and front desk can assign an employee', function () {
    $employee = Employee::factory()->create();

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $transaction = ServiceTransaction::factory()->create();
        $detail = pendingLine($transaction);

        assignmentLines($user, $transaction)->call('assignEmployee', $detail->id, (string) $employee->id);

        expect($detail->fresh()->assigned_employee_id)->toBe($employee->id);
    }
});

test('assigning saves the employee and confirms it', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, (string) $employee->id)
        ->assertHasNoErrors()
        ->assertSee('Maria Santos was assigned to');

    expect($detail->fresh()->employee->full_name)->toBe('Maria Santos');
});

test('different services can have different employees independently', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create();
    $ana = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    [$first, $second, $third] = [pendingLine($transaction), pendingLine($transaction), pendingLine($transaction)];

    $component = assignmentLines($user, $transaction);
    $component->call('assignEmployee', $first->id, (string) $maria->id);
    $component->call('assignEmployee', $second->id, (string) $ana->id);

    expect($first->fresh()->assigned_employee_id)->toBe($maria->id)
        ->and($second->fresh()->assigned_employee_id)->toBe($ana->id)
        ->and($third->fresh()->assigned_employee_id)->toBeNull();
});

test('the same employee can be assigned to several services', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    [$first, $second] = [pendingLine($transaction), pendingLine($transaction)];

    $component = assignmentLines($user, $transaction);
    $component->call('assignEmployee', $first->id, (string) $employee->id);
    $component->call('assignEmployee', $second->id, (string) $employee->id);

    expect($employee->transactionDetails()->count())->toBe(2);
});

test('an assignment can be changed while the service is pending', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create();
    $ana = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction, ['assigned_employee_id' => $maria->id]);

    assignmentLines($user, $transaction)->call('assignEmployee', $detail->id, (string) $ana->id);

    expect($detail->fresh()->assigned_employee_id)->toBe($ana->id);
});

test('an assignment can be cleared', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction, ['assigned_employee_id' => $employee->id]);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, '')
        ->assertSee('is now unassigned.');

    expect($detail->fresh()->assigned_employee_id)->toBeNull();
});

test('the employee must exist', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, '9999')
        ->assertSee('Please choose a valid employee.');

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, 'abc')
        ->assertSee('Please choose a valid employee.');

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, "1 OR 1=1")
        ->assertSee('Please choose a valid employee.');

    expect($detail->fresh()->assigned_employee_id)->toBeNull();
});

test('an inactive employee cannot be newly assigned', function () {
    $user = User::factory()->frontDesk()->create();
    $inactive = Employee::factory()->inactive()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = pendingLine($transaction);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, (string) $inactive->id)
        ->assertSee('That employee is inactive and cannot be assigned.');

    expect($detail->fresh()->assigned_employee_id)->toBeNull();
});

test('an employee who was deactivated after being assigned stays shown and can be kept', function () {
    $user = User::factory()->frontDesk()->create();
    $inactive = Employee::factory()->inactive()->create(['full_name' => 'Gone Person']);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    $detail = pendingLine($transaction, ['assigned_employee_id' => $inactive->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Gone Person')
        ->assertSee('inactive');

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, (string) $inactive->id)
        ->assertDontSee('cannot be assigned');

    expect($detail->fresh()->assigned_employee_id)->toBe($inactive->id);
});

test('the employee cannot be changed once the service has started', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create();
    $ana = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = TransactionDetail::factory()->inProgress()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $maria->id,
    ]);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, (string) $ana->id)
        ->assertSee('only be changed before the service has started');

    expect($detail->fresh()->assigned_employee_id)->toBe($maria->id);
});

test('the employee cannot be changed on a paid transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->paid()->create();
    $detail = pendingLine($transaction);

    assignmentLines($user, $transaction)
        ->call('assignEmployee', $detail->id, (string) $employee->id)
        ->assertSee('This transaction is already paid');

    expect($detail->fresh()->assigned_employee_id)->toBeNull();
});

test('a line from another transaction cannot be assigned from this one', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $mine = ServiceTransaction::factory()->create();
    $theirs = ServiceTransaction::factory()->create();
    $theirLine = pendingLine($theirs);

    assignmentLines($user, $mine)
        ->call('assignEmployee', $theirLine->id, (string) $employee->id)
        ->assertSee('That service entry no longer exists.');

    expect($theirLine->fresh()->assigned_employee_id)->toBeNull();
});

test('the dropdown lists active employees only, with their id and job title', function () {
    $user = User::factory()->frontDesk()->create();
    Employee::factory()->create(['full_name' => 'Maria Santos', 'job_title' => 'Therapist']);
    Employee::factory()->create(['full_name' => 'Ana Reyes', 'job_title' => 'Nail Technician']);
    Employee::factory()->inactive()->create(['full_name' => 'Gone Person']);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    pendingLine($transaction);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Unassigned')
        ->assertSee('Maria Santos (EMP-001) · Therapist')
        ->assertSee('Ana Reyes (EMP-002) · Nail Technician')
        ->assertDontSee('Gone Person');
});

test('a message shows when no active employees exist', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    pendingLine($transaction);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('No active employees are available to assign.');
});

test('the page shows who is assigned and how many lines are assigned', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    pendingLine($transaction, ['assigned_employee_id' => $employee->id]);
    pendingLine($transaction);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('2 of 50 service entries')
        ->assertSee('1 assigned');
});

test('started lines show the employee as text, not a dropdown', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->inProgress()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
    ]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Maria Santos')
        ->assertDontSee('Employee for')
        ->assertDontSee('Remove');
});

test('an employee with pending or in-progress services cannot be deactivated', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    TransactionDetail::factory()->assignedTo($employee)->create();
    TransactionDetail::factory()->assignedTo($employee)->inProgress()->create();

    Livewire::actingAs($admin)->test(EmployeeIndex::class)
        ->call('toggleActive', $employee->id)
        ->assertSee('Maria Santos cannot be deactivated: they still have 2 pending or in-progress services.');

    expect($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->openServicesCount())->toBe(2);
});

test('an employee with only finished or cancelled services can be deactivated', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    TransactionDetail::factory()->assignedTo($employee)->create(['service_status' => ServiceStatus::Completed]);
    TransactionDetail::factory()->assignedTo($employee)->create(['service_status' => ServiceStatus::Cancelled]);

    Livewire::actingAs($admin)->test(EmployeeIndex::class)->call('toggleActive', $employee->id);

    expect($employee->fresh()->is_active)->toBeFalse();
});

test('the details page also blocks deactivating an employee with open services', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    TransactionDetail::factory()->assignedTo($employee)->create();

    Livewire::actingAs($admin)->test(StatusToggle::class, ['employee' => $employee])
        ->call('toggle')
        ->assertRedirect(route('employees.show', $employee));

    expect($employee->fresh()->is_active)->toBeTrue()
        ->and(session('error'))->toContain('cannot be deactivated');
});

test('an inactive employee can always be reactivated', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->inactive()->create();

    Livewire::actingAs($admin)->test(EmployeeIndex::class)->call('toggleActive', $employee->id);

    expect($employee->fresh()->is_active)->toBeTrue();
});