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
    $this->travelTo(Carbon::parse('2026-12-14 12:00:00'));
});

function rvfTransaction(string $paidAt, float|int $price): TransactionDetail
{
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse($paidAt)]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['price' => $price])->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'service_price' => $price,
        'discount_amount' => 0,
        'service_status' => ServiceStatus::Completed,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function rvfHealthyMonth(): TransactionDetail
{
    $line = rvfTransaction('2026-11-10 10:00', 500);
    rvfTransaction('2026-11-20 10:00', 250);

    Expense::factory()->create(['expense_date' => '2026-11-05', 'amount' => 300, 'payment_status' => 'paid', 'payment_date' => '2026-11-06']);
    Expense::factory()->create(['expense_date' => '2026-11-07', 'amount' => 900]);

    SalaryRecord::factory()->paid()->forPeriod('2026-11-01', '2026-11-15')->create(['payment_date' => '2026-11-16', 'basic_salary' => 4000]);
    SalaryRecord::factory()->forPeriod('2026-11-16', '2026-11-30')->create(['basic_salary' => 4500]);

    return $line;
}

function rvfNovember(): array
{
    return ['--from' => '2026-11-01', '--to' => '2026-11-30'];
}

test('it passes on an empty database', function () {
    $this->artisan('reports:verify')
        ->expectsOutputToContain('service_transactions: payment_status, paid_at')
        ->expectsOutputToContain('The reports agree with the underlying records.')
        ->assertSuccessful();
});

test('it checks this month and last month when no dates are given', function () {
    $this->artisan('reports:verify')
        ->expectsOutputToContain('Period: Dec 1, 2026 to Dec 31, 2026 (31 days)')
        ->expectsOutputToContain('Period: Nov 1, 2026 to Nov 30, 2026 (30 days)')
        ->assertSuccessful();
});

test('it checks only the period it is given', function () {
    $this->artisan('reports:verify', rvfNovember())
        ->expectsOutputToContain('Period: Nov 1, 2026 to Nov 30, 2026 (30 days)')
        ->doesntExpectOutputToContain('Period: Dec 1, 2026')
        ->assertSuccessful();
});

test('it refuses an invalid or incomplete period', function () {
    $this->artisan('reports:verify', ['--from' => '2026-11-30', '--to' => '2026-11-01'])
        ->expectsOutputToContain('The start date cannot be after the end date.')
        ->assertFailed();

    $this->artisan('reports:verify', ['--from' => '2026-11-01'])
        ->expectsOutputToContain('Choose both a start date and an end date.')
        ->assertFailed();

    $this->artisan('reports:verify', ['--from' => '2026-02-31', '--to' => '2026-03-05'])
        ->expectsOutputToContain('Enter valid dates')
        ->assertFailed();
});

test('it passes on healthy data and reports every check', function () {
    rvfHealthyMonth();

    $this->artisan('reports:verify', rvfNovember())
        ->expectsOutputToContain('Income matches the underlying records')
        ->expectsOutputToContain('Services performed and commission matches the underlying records')
        ->expectsOutputToContain('Income: the completed services add up to the transaction totals')
        ->expectsOutputToContain('Income by category matches the underlying records')
        ->expectsOutputToContain('Income by service matches the underlying records')
        ->expectsOutputToContain('Income by employee matches the underlying records')
        ->expectsOutputToContain('Income listings matches the underlying records')
        ->expectsOutputToContain('Expenses by expense date matches the underlying records')
        ->expectsOutputToContain('Expenses by payment date matches the underlying records')
        ->expectsOutputToContain('Expense categories by expense date matches the underlying records')
        ->expectsOutputToContain('Expense list by payment date matches the underlying records')
        ->expectsOutputToContain('Salary by pay period matches the underlying records')
        ->expectsOutputToContain('Salary by payment date matches the underlying records')
        ->expectsOutputToContain('Salary by pay period: the saved net salaries equal basic + commission + allowance - deductions')
        ->expectsOutputToContain('Salary list by pay period matches the underlying records')
        ->expectsOutputToContain('Financial summary matches the underlying records')
        ->expectsOutputToContain('Splitting the period in two adds up to the whole period, so nothing is counted twice')
        ->expectsOutputToContain('Checked in')
        ->expectsOutputToContain('The reports agree with the underlying records.')
        ->assertSuccessful();
});

test('a single day cannot be split and says so', function () {
    rvfHealthyMonth();

    $this->artisan('reports:verify', ['--from' => '2026-11-10', '--to' => '2026-11-10'])
        ->expectsOutputToContain('A single-day period cannot be split, so the double-counting check is skipped')
        ->assertSuccessful();
});

test('it flags completed services that do not add up to their transactions', function () {
    $line = rvfHealthyMonth();

    DB::table('transaction_details')->where('id', $line->id)->update(['net_amount' => 1]);

    $this->artisan('reports:verify', rvfNovember())
        ->expectsOutputToContain('Income: the completed services do not add up to the transaction totals')
        ->assertFailed();
});

test('it flags a missing index', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Dropping an index inside a test is only safe on SQLite.');
    }

    Schema::table('service_transactions', fn ($table) => $table->dropIndex('service_transactions_payment_status_paid_at_index'));

    $this->artisan('reports:verify', rvfNovember())
        ->expectsOutputToContain('service_transactions has no index on payment_status, paid_at')
        ->assertFailed();
});

test('it flags saved net salaries that do not add up', function () {
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL refuses the inconsistent net by itself, which is the intended protection.');
    }

    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['basic_salary' => 4000]);

    DB::table('salary_records')->update(['net_salary' => 1]);

    $this->artisan('reports:verify', rvfNovember())
        ->expectsOutputToContain('Salary by pay period: the saved net salaries do not equal basic + commission + allowance - deductions')
        ->assertFailed();
});

test('it changes no data', function () {
    rvfHealthyMonth();

    $snapshot = fn () => collect(['service_transactions', 'transaction_details', 'expenses', 'salary_records'])
        ->mapWithKeys(fn ($table) => [$table => [DB::table($table)->count(), DB::table($table)->max('updated_at')]])
        ->all();

    $before = $snapshot();

    $this->artisan('reports:verify')->run();
    $this->artisan('reports:verify', rvfNovember())->assertSuccessful();

    expect($snapshot())->toBe($before);
});