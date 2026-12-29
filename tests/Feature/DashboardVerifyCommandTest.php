<?php

use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
});

function dvcLine(ServiceTransaction $transaction, ServiceStatus $status, array $extra = []): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['price' => 500])->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'duration' => 60,
        'service_price' => 500,
        'discount_amount' => 0,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ], $extra));
}

function dvcHealthyDay(): TransactionDetail
{
    $paid = ServiceTransaction::factory()->create(['transacted_at' => now()->subHours(3), 'payment_status' => 'paid', 'paid_at' => now()->subHour()]);
    $completed = dvcLine($paid, ServiceStatus::Completed, ['started_at' => now()->subHours(3), 'ended_at' => now()->subMinutes(90)]);
    $paid->recalculate();

    $open = ServiceTransaction::factory()->create(['transacted_at' => now()->subHours(2)]);
    dvcLine($open, ServiceStatus::Pending, ['assigned_employee_id' => null]);
    dvcLine($open, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(90), 'duration' => 60]);
    dvcLine($open, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(10), 'duration' => 60]);
    $open->recalculate();

    Expense::factory()->create(['expense_date' => '2026-12-10', 'amount' => 300, 'payment_status' => 'paid', 'payment_date' => '2026-12-16']);
    Expense::factory()->create(['expense_date' => '2026-12-16', 'amount' => 900]);

    SalaryRecord::factory()->paid()->forPeriod('2026-11-01', '2026-11-15')->create(['payment_date' => '2026-12-16', 'basic_salary' => 4000]);
    SalaryRecord::factory()->forPeriod('2026-12-10', '2026-12-20')->create(['basic_salary' => 3000]);

    return $completed;
}

test('it passes on an empty database', function () {
    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('Day checked: Dec 16, 2026')
        ->expectsOutputToContain('transaction_details: service_status, ended_at')
        ->expectsOutputToContain('The dashboard agrees with the underlying records.')
        ->assertSuccessful();
});

test('it passes on healthy data and reports every check', function () {
    dvcHealthyDay();

    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('Cards matches the underlying records')
        ->expectsOutputToContain('Activity counts matches the underlying records')
        ->expectsOutputToContain('The ongoing list holds the right services in the right order')
        ->expectsOutputToContain('Ongoing list size matches the underlying records')
        ->expectsOutputToContain('The latest 2 transactions, their payment statuses and amounts match')
        ->expectsOutputToContain('Cash balance for today matches the underlying records')
        ->expectsOutputToContain('Cash balance for this month matches the underlying records')
        ->expectsOutputToContain('Unpaid items for today (information only) matches the underlying records')
        ->expectsOutputToContain('Unpaid salary records for this month (information only) matches the underlying records')
        ->expectsOutputToContain('Checked in')
        ->expectsOutputToContain('The dashboard agrees with the underlying records.')
        ->assertSuccessful();
});

test('it can check another day', function () {
    dvcHealthyDay();

    $this->artisan('dashboard:verify', ['--date' => '2026-12-10'])
        ->expectsOutputToContain('Day checked: Dec 10, 2026')
        ->expectsOutputToContain('The dashboard agrees with the underlying records.')
        ->assertSuccessful();
});

test('it refuses an invalid date', function () {
    $this->artisan('dashboard:verify', ['--date' => '2026-02-31'])
        ->expectsOutputToContain('Enter valid dates')
        ->assertFailed();
});

test('it flags completed services with no end time', function () {
    $line = dvcHealthyDay();

    DB::table('transaction_details')->where('id', $line->id)->update(['ended_at' => null]);

    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('Completed services with no end time (they would be missed from Completed today): 1')
        ->assertFailed();
});

test('it flags services in progress with no start time', function () {
    $open = ServiceTransaction::factory()->create(['transacted_at' => now()]);
    $line = dvcLine($open, ServiceStatus::InProgress, ['started_at' => now()->subMinutes(5)]);

    DB::table('transaction_details')->where('id', $line->id)->update(['started_at' => null]);

    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('Services in progress with no start time (their countdown cannot run): 1')
        ->assertFailed();
});

test('it flags a paid transaction that still has unfinished services', function () {
    $paid = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => now()]);
    dvcLine($paid, ServiceStatus::Pending);

    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('Paid transactions that still have pending or in-progress services: 1')
        ->assertFailed();
});

test('it flags a missing index', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Dropping an index inside a test is only safe on SQLite.');
    }

    Schema::table('transaction_details', fn ($table) => $table->dropIndex('transaction_details_service_status_ended_at_index'));

    $this->artisan('dashboard:verify')
        ->expectsOutputToContain('transaction_details has no index on service_status, ended_at')
        ->assertFailed();
});

test('it changes no data', function () {
    dvcHealthyDay();

    $snapshot = fn () => collect(['service_transactions', 'transaction_details', 'expenses', 'salary_records'])
        ->mapWithKeys(fn ($table) => [$table => [DB::table($table)->count(), DB::table($table)->max('updated_at')]])
        ->all();

    $before = $snapshot();

    $this->artisan('dashboard:verify')->assertSuccessful();

    expect($snapshot())->toBe($before);
});