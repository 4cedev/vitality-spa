<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceLocation;
use App\Enums\ServiceStatus;
use App\Enums\TransactionType;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function fkTargetsOf(string $table): array
{
    return collect(Schema::getForeignKeys($table))
        ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']])
        ->all();
}

test('the service_transactions table has the expected columns', function () {
    expect(Schema::hasColumns('service_transactions', [
        'id', 'transaction_id', 'transacted_at', 'transaction_type', 'scheduled_at',
        'primary_customer_name', 'number_of_customers', 'service_location',
        'total_amount', 'discount_amount', 'net_amount', 'payment_status',
        'paid_at', 'created_by', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

test('the transaction_details table has the expected columns', function () {
    expect(Schema::hasColumns('transaction_details', [
        'id', 'service_transaction_id', 'service_id', 'assigned_employee_id',
        'duration', 'service_price', 'discount_amount', 'net_amount', 'commission',
        'service_status', 'started_at', 'ended_at', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

test('the tables have the expected foreign keys', function () {
    expect(fkTargetsOf('service_transactions'))->toEqual([
        'created_by' => 'users',
        'paid_by' => 'users',
    ])->and(fkTargetsOf('transaction_details'))->toEqual([
        'service_transaction_id' => 'service_transactions',
        'service_id' => 'services',
        'assigned_employee_id' => 'employees',
    ]);
});

test('the models are linked to their tables', function () {
    expect((new ServiceTransaction)->getTable())->toBe('service_transactions')
        ->and((new TransactionDetail)->getTable())->toBe('transaction_details');
});

test('transaction ids are generated in order', function () {
    $first = ServiceTransaction::factory()->create();
    $second = ServiceTransaction::factory()->create();
    $third = ServiceTransaction::factory()->create();

    expect($first->transaction_id)->toBe('ST-0001')
        ->and($second->transaction_id)->toBe('ST-0002')
        ->and($third->transaction_id)->toBe('ST-0003');
});

test('numbering continues from the latest transaction', function () {
    ServiceTransaction::factory()->create(['transaction_id' => 'ST-0009']);

    expect(ServiceTransaction::factory()->create()->transaction_id)->toBe('ST-0010');
});

test('numbering grows past four digits', function () {
    ServiceTransaction::factory()->create(['transaction_id' => 'ST-9999']);

    expect(ServiceTransaction::factory()->create()->transaction_id)->toBe('ST-10000');
});

test('transaction ids must be unique', function () {
    ServiceTransaction::factory()->create();

    expect(fn () => ServiceTransaction::factory()->create(['transaction_id' => 'ST-0001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('the transaction id cannot be set through mass assignment', function () {
    $this->actingAs(User::factory()->create());

    $transaction = ServiceTransaction::create([
        'transaction_id' => 'ST-5000',
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Test Customer',
        'service_location' => 'on_site',
    ]);

    expect($transaction->transaction_id)->toBe('ST-0001');
});

test('amounts and payment fields cannot be set through mass assignment', function () {
    $this->actingAs(User::factory()->create());

    $transaction = ServiceTransaction::create([
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Test Customer',
        'service_location' => 'on_site',
        'total_amount' => 9999,
        'net_amount' => 9999,
        'payment_status' => 'paid',
    ]);

    expect($transaction->total_amount)->toBe('0.00')
        ->and($transaction->net_amount)->toBe('0.00')
        ->and($transaction->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('a new transaction has sensible defaults', function () {
    $this->actingAs(User::factory()->create());

    $transaction = ServiceTransaction::create([
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Test Customer',
        'service_location' => 'on_site',
    ]);

    $fresh = $transaction->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($fresh->number_of_customers)->toBe(1)
        ->and($fresh->total_amount)->toBe('0.00')
        ->and($fresh->discount_amount)->toBe('0.00')
        ->and($fresh->net_amount)->toBe('0.00')
        ->and($fresh->paid_at)->toBeNull()
        ->and($fresh->scheduled_at)->toBeNull()
        ->and($fresh->transacted_at)->not->toBeNull();
});

test('the signed in user is recorded as the creator', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $transaction = ServiceTransaction::create([
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Test Customer',
        'service_location' => 'on_site',
    ]);

    expect($transaction->created_by)->toBe($user->id)
        ->and($transaction->creator->is($user))->toBeTrue()
        ->and($user->serviceTransactions)->toHaveCount(1);
});

test('types, locations and statuses are stored as enums', function () {
    $transaction = ServiceTransaction::factory()->appointment()->create([
        'service_location' => ServiceLocation::HotelService,
    ])->fresh();

    expect($transaction->transaction_type)->toBe(TransactionType::Appointment)
        ->and($transaction->transaction_type->label())->toBe('Appointment')
        ->and($transaction->service_location)->toBe(ServiceLocation::HotelService)
        ->and($transaction->service_location->label())->toBe('Hotel Service')
        ->and($transaction->scheduled_at)->not->toBeNull();

    expect(ServiceStatus::InProgress->label())->toBe('In Progress')
        ->and(PaymentStatus::Paid->label())->toBe('Paid')
        ->and(TransactionType::WalkIn->label())->toBe('Walk-in')
        ->and(ServiceLocation::HomeService->label())->toBe('Home Service');
});

test('a transaction can hold several services, each with a service and an employee', function () {
    $transaction = ServiceTransaction::factory()->create(['number_of_customers' => 2]);
    $massage = Service::factory()->create(['service_name' => 'Swedish Massage']);
    $scrub = Service::factory()->create(['service_name' => 'Sea Salt Body Scrub']);
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);

    $transaction->details()->create(['service_id' => $massage->id, 'assigned_employee_id' => $maria->id, 'duration' => 60, 'service_price' => 600]);
    $transaction->details()->create(['service_id' => $scrub->id, 'assigned_employee_id' => $ana->id, 'duration' => 90, 'service_price' => 900]);

    $details = $transaction->fresh()->details;

    expect($details)->toHaveCount(2)
        ->and($details[0]->service->service_name)->toBe('Swedish Massage')
        ->and($details[0]->employee->full_name)->toBe('Maria Santos')
        ->and($details[0]->transaction->is($transaction))->toBeTrue()
        ->and($details[1]->service->service_name)->toBe('Sea Salt Body Scrub')
        ->and($details[1]->employee->full_name)->toBe('Ana Reyes');
});

test('the other side of each relationship works', function () {
    $employee = Employee::factory()->create();
    $service = Service::factory()->create();
    $transaction = ServiceTransaction::factory()->create();

    $transaction->details()->create(['service_id' => $service->id, 'assigned_employee_id' => $employee->id, 'service_price' => 500]);

    expect($employee->transactionDetails)->toHaveCount(1)
        ->and($service->transactionDetails)->toHaveCount(1);
});

test('a detail starts as pending with zeroed amounts', function () {
    $transaction = ServiceTransaction::factory()->create();
    $service = Service::factory()->create();

    $detail = $transaction->details()->create(['service_id' => $service->id, 'service_price' => 600]);
    $fresh = $detail->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Pending)
        ->and($fresh->discount_amount)->toBe('0.00')
        ->and($fresh->net_amount)->toBe('0.00')
        ->and($fresh->commission)->toBe('0.00')
        ->and($fresh->started_at)->toBeNull()
        ->and($fresh->ended_at)->toBeNull();
});

test('status, net amount and commission cannot be set through mass assignment', function () {
    $transaction = ServiceTransaction::factory()->create();
    $service = Service::factory()->create();

    $detail = $transaction->details()->create([
        'service_id' => $service->id,
        'service_price' => 600,
        'net_amount' => 9999,
        'commission' => 9999,
        'service_status' => 'completed',
    ]);

    expect($detail->service_status)->toBe(ServiceStatus::Pending)
        ->and($detail->net_amount)->toBe('0.00')
        ->and($detail->commission)->toBe('0.00');
});

test('an employee can be assigned later', function () {
    $transaction = ServiceTransaction::factory()->create();
    $service = Service::factory()->create();
    $employee = Employee::factory()->create();

    $detail = $transaction->details()->create(['service_id' => $service->id, 'service_price' => 600]);

    expect($detail->fresh()->assigned_employee_id)->toBeNull()
        ->and($detail->fresh()->employee)->toBeNull();

    $detail->update(['assigned_employee_id' => $employee->id]);

    expect($detail->fresh()->employee->is($employee))->toBeTrue();
});

test('the price is a snapshot and does not change when the service price changes', function () {
    $service = Service::factory()->create(['price' => 600]);
    $detail = TransactionDetail::factory()->create(['service_id' => $service->id, 'service_price' => $service->price]);

    $service->update(['price' => 900]);

    expect($detail->fresh()->service_price)->toBe('600.00')
        ->and($service->fresh()->price)->toBe('900.00');
});

test('money keeps two decimal places', function () {
    $detail = TransactionDetail::factory()->create(['service_price' => 1100.5, 'discount_amount' => 100.25]);

    expect($detail->fresh()->service_price)->toBe('1100.50')
        ->and($detail->fresh()->discount_amount)->toBe('100.25');
});

test('a service with transaction details cannot be deleted', function () {
    $detail = TransactionDetail::factory()->create();

    expect(fn () => $detail->service->delete())->toThrow(QueryException::class);
    expect(Service::count())->toBe(1);
});

test('an employee with transaction details cannot be deleted', function () {
    $detail = TransactionDetail::factory()->assignedTo()->create();

    expect(fn () => $detail->employee->delete())->toThrow(QueryException::class);
    expect(Employee::count())->toBe(1);
});

test('a user who recorded transactions cannot be deleted', function () {
    $transaction = ServiceTransaction::factory()->create();

    expect(fn () => $transaction->creator->delete())->toThrow(QueryException::class);
});

test('deleting a transaction removes its details', function () {
    $transaction = ServiceTransaction::factory()->create();
    TransactionDetail::factory()->count(2)->create(['service_transaction_id' => $transaction->id]);

    $transaction->delete();

    expect(TransactionDetail::count())->toBe(0);
});

test('a detail must belong to an existing transaction and service', function () {
    expect(fn () => TransactionDetail::factory()->create(['service_transaction_id' => 9999]))
        ->toThrow(QueryException::class);

    expect(fn () => TransactionDetail::factory()->create(['service_id' => 9999]))
        ->toThrow(QueryException::class);
});

test('transactions are looked up by their transaction id in urls', function () {
    ServiceTransaction::factory()->create();

    expect((new ServiceTransaction)->getRouteKeyName())->toBe('transaction_id')
        ->and(ServiceTransaction::where('transaction_id', 'ST-0001')->exists())->toBeTrue();
});