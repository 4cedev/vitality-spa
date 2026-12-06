<?php

use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Support\SalaryCalculator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

// One service line for an employee. By default it sits in a transaction paid at $paidAt,
// and the amounts are calculated the same way the application calculates them.
function calcLine(
    Employee $employee,
    string $paidAt,
    float|int|string $price,
    float|int|string $discount = 0,
    ServiceStatus $status = ServiceStatus::Completed,
    ?ServiceTransaction $transaction = null,
): TransactionDetail {
    $transaction ??= ServiceTransaction::factory()->create([
        'payment_status' => 'paid',
        'paid_at' => Carbon::parse($paidAt),
    ]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => $price,
        'discount_amount' => $discount,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function calcNovember(Employee $employee, mixed $basic = 0, mixed ...$rest)
{
    return SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', $basic, ...$rest);
}

test('the worked example: commission is 30 percent of each service net amount', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 500, 50);   // net 450 -> 135
    calcLine($employee, '2026-11-10 11:00', 350);       // net 350 -> 105
    calcLine($employee, '2026-11-20 15:00', 250);       // net 250 -> 75

    $result = calcNovember($employee, 10000);

    expect($result->serviceCount)->toBe(3)
        ->and($result->commissionCents)->toBe(31500)          // 30% of 1,050
        ->and($result->expectedCommissionCents)->toBe(31500)
        ->and($result->mismatchCount)->toBe(0)
        ->and($result->isConsistent())->toBeTrue()
        ->and($result->basicCents)->toBe(1000000)
        ->and($result->allowanceCents)->toBe(0)
        ->and($result->deductionsCents)->toBe(0)
        ->and($result->netCents)->toBe(1031500);
});

test('commission is rounded half up to the centavo on each service', function () {
    $employee = Employee::factory()->create();
    $first = calcLine($employee, '2026-11-05 10:00', '33.35');
    calcLine($employee, '2026-11-06 10:00', '33.35');
    calcLine($employee, '2026-11-07 10:00', '0.10');

    expect($first->commission)->toBe('10.01');

    $result = calcNovember($employee);

    // 10.01 + 10.01 + 0.03, and never 30% of the total
    expect($result->commissionCents)->toBe(2005)
        ->and($result->mismatchCount)->toBe(0);
});

test('only completed services count', function () {
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-11-05 10:00')]);
    calcLine($employee, '', 500, 0, ServiceStatus::Completed, $transaction);
    calcLine($employee, '', 400, 0, ServiceStatus::Pending, $transaction);
    calcLine($employee, '', 300, 0, ServiceStatus::InProgress, $transaction);
    calcLine($employee, '', 200, 0, ServiceStatus::Cancelled, $transaction);

    $result = calcNovember($employee);

    expect($result->serviceCount)->toBe(1)
        ->and($result->commissionCents)->toBe(15000);
});

test('only services in paid transactions count', function () {
    $employee = Employee::factory()->create();
    $unpaid = ServiceTransaction::factory()->create();
    calcLine($employee, '', 800, 0, ServiceStatus::Completed, $unpaid);
    calcLine($employee, '2026-11-05 10:00', 500);

    $result = calcNovember($employee);

    expect($result->serviceCount)->toBe(1)
        ->and($result->commissionCents)->toBe(15000);
});

test('only the services of this employee count', function () {
    $employee = Employee::factory()->create();
    $other = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 500);
    calcLine($other, '2026-11-05 10:00', 9000);

    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-11-06 10:00')]);
    $unassigned = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => null,
        'service_price' => 7000,
        'service_status' => ServiceStatus::Completed,
        'net_amount' => 0,
        'commission' => 0,
    ]);
    $transaction->recalculate();

    expect(calcNovember($employee)->commissionCents)->toBe(15000)
        ->and(calcNovember($other)->commissionCents)->toBe(270000);
});

test('an inactive employee is still paid for the services they did', function () {
    $employee = Employee::factory()->inactive()->create();
    calcLine($employee, '2026-11-05 10:00', 500);

    expect(calcNovember($employee)->commissionCents)->toBe(15000);
});

test('the period includes the whole first and last day and nothing outside it', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-10-31 23:59:59', 100);
    calcLine($employee, '2026-11-01 00:00:00', 100);
    calcLine($employee, '2026-11-15 23:59:59', 100);
    calcLine($employee, '2026-11-16 00:00:00', 100);
    calcLine($employee, '2026-12-01 00:00:00', 100);

    $count = fn (string $from, string $to) => SalaryCalculator::calculate($employee, $from, $to, 0)->serviceCount;

    expect($count('2026-11-01', '2026-11-15'))->toBe(2)
        ->and($count('2026-11-16', '2026-11-30'))->toBe(1)
        ->and($count('2026-11-01', '2026-11-30'))->toBe(3)
        ->and($count('2026-10-31', '2026-10-31'))->toBe(1)
        ->and($count('2026-11-10', '2026-11-10'))->toBe(0);
});

test('two adjacent periods never count the same service twice', function () {
    $employee = Employee::factory()->create();

    foreach (['2026-11-01 08:00', '2026-11-08 12:00', '2026-11-15 23:59:59', '2026-11-16 00:00:00', '2026-11-22 09:30', '2026-11-30 18:00'] as $paidAt) {
        calcLine($employee, $paidAt, 500);
    }

    $first = SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 0);
    $second = SalaryCalculator::calculate($employee, '2026-11-16', '2026-11-30', 0);
    $whole = calcNovember($employee);

    expect($first->serviceCount + $second->serviceCount)->toBe($whole->serviceCount)
        ->and($first->commissionCents + $second->commissionCents)->toBe($whole->commissionCents)
        ->and($whole->serviceCount)->toBe(6);
});

test('commission belongs to the period when the transaction was paid, not when the service ended', function () {
    $employee = Employee::factory()->create();
    $line = calcLine($employee, '2026-11-01 09:00', 500);
    $line->forceFill([
        'started_at' => Carbon::parse('2026-10-31 22:00'),
        'ended_at' => Carbon::parse('2026-10-31 23:00'),
    ])->save();

    expect(SalaryCalculator::calculate($employee, '2026-10-01', '2026-10-31', 0)->serviceCount)->toBe(0)
        ->and(calcNovember($employee)->serviceCount)->toBe(1);
});

test('an employee with no eligible services has no commission', function () {
    $employee = Employee::factory()->create();

    $result = calcNovember($employee, 5000);

    expect($result->serviceCount)->toBe(0)
        ->and($result->commissionCents)->toBe(0)
        ->and($result->isConsistent())->toBeTrue()
        ->and($result->netCents)->toBe(500000);
});

test('a daily allowance is the rate times the days', function () {
    $employee = Employee::factory()->create();

    $result = SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, 150, 12);

    expect($result->dailyAllowanceCents)->toBe(15000)
        ->and($result->allowanceDays)->toBe(12)
        ->and($result->allowanceCents)->toBe(180000)
        ->and($result->netCents)->toBe(680000);

    expect(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, 150, 0)->allowanceCents)->toBe(0)
        ->and(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, 150)->allowanceCents)->toBe(0)
        ->and(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, '', '')->allowanceCents)->toBe(0)
        ->and(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, 150, 15)->allowanceCents)->toBe(225000);
});

test('the allowance days cannot be more than the days in the pay period', function () {
    $employee = Employee::factory()->create();

    expect(fn () => SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-15', 5000, 0, 150, 16))
        ->toThrow(DomainException::class, 'The allowance days cannot be more than the 15 days in the pay period.');
});

test('the allowance days must be a whole number', function () {
    $employee = Employee::factory()->create();

    foreach (['1.5', 'abc', '-1', 1.5, -2] as $bad) {
        expect(fn () => SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', 5000, 0, 150, $bad))
            ->toThrow(DomainException::class, 'The allowance days must be a whole number.');
    }
});

test('the daily allowance rate must be a clean amount', function () {
    $employee = Employee::factory()->create();

    foreach (['abc', '-5', '10.005', '1,100', '100000000'] as $bad) {
        expect(fn () => SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', 5000, 0, $bad, 5))
            ->toThrow(DomainException::class);
    }
});

test('deductions reduce the net salary', function () {
    $employee = Employee::factory()->create();

    $result = calcNovember($employee, 5000, '300.25');

    expect($result->deductionsCents)->toBe(30025)
        ->and($result->netCents)->toBe(469975);
});

test('deductions cannot be more than the total earnings', function () {
    $employee = Employee::factory()->create();

    expect(fn () => calcNovember($employee, 5000, '5000.01'))
        ->toThrow(DomainException::class, 'The deductions cannot be more than the total earnings.');

    expect(calcNovember($employee, 5000, 5000)->netCents)->toBe(0);
});

test('commission and allowance count as earnings that deductions can use', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 1000);   // commission 300

    expect(calcNovember($employee, 0, 300)->netCents)->toBe(0);

    expect(fn () => calcNovember($employee, 0, '300.01'))->toThrow(DomainException::class);
});

test('the full formula: basic plus commission plus allowance minus deductions', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 500, 50);
    calcLine($employee, '2026-11-10 11:00', 350);
    calcLine($employee, '2026-11-20 15:00', 250);

    // 10,000.00 + 315.00 + (150 x 12 = 1,800.00) - 300.25
    $result = calcNovember($employee, 10000, '300.25', 150, 12);

    expect($result->earningsCents())->toBe(1211500)
        ->and($result->netCents)->toBe(1181475)
        ->and($result->earningsCents() - $result->deductionsCents)->toBe($result->netCents);
});

test('money is added up to the exact centavo', function () {
    $employee = Employee::factory()->create();

    expect(calcNovember($employee, '0.10', '0.00', '0.20', 1)->netCents)->toBe(30);
});

test('the basic salary is required and every amount must be clean', function () {
    $employee = Employee::factory()->create();

    foreach ([null, ''] as $missing) {
        expect(fn () => calcNovember($employee, $missing))->toThrow(DomainException::class, 'The basic salary is required.');
    }

    foreach (['abc', '-1', '10.005', '100000000', '1,100', '1e3'] as $bad) {
        expect(fn () => calcNovember($employee, $bad))->toThrow(DomainException::class);
        expect(fn () => calcNovember($employee, 5000, $bad))->toThrow(DomainException::class);
    }

    expect(calcNovember($employee, 0)->netCents)->toBe(0)
        ->and(calcNovember($employee, '99999999.99')->netCents)->toBe(9999999999);
});

test('the net salary cannot be too large for the column', function () {
    $employee = Employee::factory()->create();

    expect(fn () => calcNovember($employee, '99999999.99', 0, '0.01', 1))
        ->toThrow(DomainException::class, 'is too large.');
});

test('the pay period must be valid', function () {
    $employee = Employee::factory()->create();

    expect(fn () => SalaryCalculator::calculate($employee, '2026-02-31', '2026-03-15', 0))->toThrow(DomainException::class, 'not a valid date');
    expect(fn () => SalaryCalculator::calculate($employee, 'not a date', '2026-03-15', 0))->toThrow(DomainException::class, 'not a valid date');
    expect(fn () => SalaryCalculator::calculate($employee, '2026-11-16', '2026-11-15', 0))->toThrow(DomainException::class, 'The pay period cannot end before it starts.');
    expect(fn () => SalaryCalculator::calculate($employee, '1999-12-31', '2000-01-15', 0))->toThrow(DomainException::class, 'The pay period start date is not valid.');
    expect(fn () => SalaryCalculator::calculate($employee, '2025-01-01', '2026-01-02', 0))->toThrow(DomainException::class, 'The pay period cannot be longer than 366 days.');

    expect(SalaryCalculator::calculate($employee, '2025-01-01', '2026-01-01', 0)->periodDays)->toBe(366)
        ->and(SalaryCalculator::calculate($employee, '2026-11-10', '2026-11-10', 0)->periodDays)->toBe(1);
});

test('the period length counts both ends and accepts dates as text or as dates', function () {
    expect(SalaryCalculator::periodDays('2026-11-01', '2026-11-15'))->toBe(15)
        ->and(SalaryCalculator::periodDays('2026-11-16', '2026-11-30'))->toBe(15)
        ->and(SalaryCalculator::periodDays('2026-11-01', '2026-11-30'))->toBe(30)
        ->and(SalaryCalculator::periodDays('2027-02-01', '2027-02-28'))->toBe(28)
        ->and(SalaryCalculator::periodDays(Carbon::parse('2026-11-01 15:00'), Carbon::parse('2026-11-30 03:00')))->toBe(30);

    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-30 23:00', 500);

    $withDates = SalaryCalculator::calculate($employee, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), 0);

    expect($withDates->serviceCount)->toBe(1)
        ->and($withDates->periodStart)->toBe('2026-11-01')
        ->and($withDates->periodEnd)->toBe('2026-11-30');
});

test('an employee can be given by number, and an unknown employee is refused', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 500);

    expect(SalaryCalculator::calculate($employee->id, '2026-11-01', '2026-11-30', 0)->commissionCents)->toBe(15000);

    expect(fn () => SalaryCalculator::calculate(99999, '2026-11-01', '2026-11-30', 0))
        ->toThrow(ModelNotFoundException::class);
});

test('the calculation matches the salary record the model would save', function () {
    $employee = Employee::factory()->create();
    calcLine($employee, '2026-11-05 10:00', 500, 50);
    calcLine($employee, '2026-11-10 11:00', 350);

    $result = calcNovember($employee, 5000, '125.50', 150, 10);
    $record = SalaryRecord::factory()->create($result->toRecordAttributes());

    expect($result->toRecordAttributes())->toMatchArray([
        'employee_id' => $employee->id,
        'pay_period_start' => '2026-11-01',
        'pay_period_end' => '2026-11-30',
        'basic_salary' => '5000.00',
        'total_commission' => '240.00',
        'allowance' => '1500.00',
        'deductions' => '125.50',
        'net_salary' => '6614.50',
    ])
        ->and($record->net_salary)->toBe('6614.50')
        ->and((int) round((float) $record->net_salary * 100))->toBe($result->netCents)
        ->and($record->total_commission)->toBe('240.00');
});

test('a saved commission that is not 30 percent of the net is reported', function () {
    $employee = Employee::factory()->create();
    $tampered = calcLine($employee, '2026-11-05 10:00', 500);
    calcLine($employee, '2026-11-06 10:00', 500);

    DB::table('transaction_details')->where('id', $tampered->id)->update(['commission' => 999]);

    $result = calcNovember($employee);

    // The saved figure is used, but the difference is flagged.
    expect($result->commissionCents)->toBe(99900 + 15000)
        ->and($result->expectedCommissionCents)->toBe(30000)
        ->and($result->mismatchCount)->toBe(1)
        ->and($result->isConsistent())->toBeFalse();
});

test('the breakdown lists the eligible services in the order they were paid', function () {
    $employee = Employee::factory()->create();
    $later = calcLine($employee, '2026-11-20 15:00', 250);
    $earlier = calcLine($employee, '2026-11-05 10:00', 500, 50);
    calcLine($employee, '2026-12-02 10:00', 999);

    $lines = SalaryCalculator::lines($employee, '2026-11-01', '2026-11-30')->get();
    $result = calcNovember($employee);

    expect($lines->pluck('id')->all())->toBe([$earlier->id, $later->id])
        ->and($lines->first()->relationLoaded('transaction'))->toBeTrue()
        ->and($lines->first()->relationLoaded('service'))->toBeTrue()
        ->and($lines->first()->transaction->paid_at->format('Y-m-d'))->toBe('2026-11-05')
        ->and($lines->count())->toBe($result->serviceCount)
        ->and($lines->sum(fn ($line) => Money_cents($line->commission)))->toBe($result->commissionCents);
});

test('calculating never saves anything', function () {
    $employee = Employee::factory()->create();
    $line = calcLine($employee, '2026-11-05 10:00', 500);
    $before = $line->fresh()->toArray();

    calcNovember($employee, 5000, 100, 150, 5);

    expect(SalaryRecord::count())->toBe(0)
        ->and($line->fresh()->toArray())->toBe($before);
});

test('the recalculate command leaves paid transactions alone', function () {
    $paid = ServiceTransaction::factory()->paid()->create();
    $unpaid = ServiceTransaction::factory()->create();

    foreach ([$paid, $unpaid] as $transaction) {
        TransactionDetail::factory()->create([
            'service_transaction_id' => $transaction->id,
            'service_price' => 500,
            'discount_amount' => 0,
            'net_amount' => 0,
            'commission' => 0,
        ]);
    }

    $this->artisan('transactions:recalculate')
        ->expectsOutputToContain('Paid transactions are never recalculated')
        ->assertSuccessful();

    expect($paid->details()->first()->net_amount)->toBe('0.00')
        ->and($paid->details()->first()->commission)->toBe('0.00')
        ->and($paid->fresh()->net_amount)->toBe('0.00')
        ->and($unpaid->details()->first()->net_amount)->toBe('500.00')
        ->and($unpaid->details()->first()->commission)->toBe('150.00');
});

function Money_cents(string $amount): int
{
    return \App\Support\Money::cents($amount);
}