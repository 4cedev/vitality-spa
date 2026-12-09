<?php

use App\Enums\PaymentStatus;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-05 12:00:00'));
});

function salaryFkTargets(string $table = 'salary_records'): array
{
    return collect(Schema::getForeignKeys($table))
        ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']])
        ->all();
}

function salaryBasics(array $overrides = []): array
{
    return array_merge([
        'employee_id' => $overrides['employee_id'] ?? Employee::factory()->create()->id,
        'pay_period_start' => '2026-11-01',
        'pay_period_end' => '2026-11-15',
        'basic_salary' => 5000,
    ], $overrides);
}

// Inserts a row straight into the table, bypassing the model's safety net.
function salaryRawRow(array $overrides = []): array
{
    return array_merge([
        'salary_id' => 'SAL-0001',
        'employee_id' => Employee::factory()->create()->id,
        'pay_period_start' => '2026-11-01',
        'pay_period_end' => '2026-11-15',
        'basic_salary' => 5000,
        'total_commission' => 0,
        'allowance' => 0,
        'deductions' => 0,
        'net_salary' => 5000,
        'payment_status' => 'unpaid',
        'payment_date' => null,
        'prepared_by' => User::factory()->create()->id,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

test('the salary_records table has the expected columns', function () {
    expect(Schema::hasColumns('salary_records', [
        'id', 'salary_id', 'employee_id', 'pay_period_start', 'pay_period_end',
        'basic_salary', 'total_commission', 'allowance', 'deductions', 'net_salary',
        'payment_status', 'payment_date', 'notes', 'prepared_by', 'paid_by',
        'deleted_at', 'deleted_by', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

test('the table links the employee and the users', function () {
    expect(salaryFkTargets())->toEqual([
        'employee_id' => 'employees',
        'prepared_by' => 'users',
        'paid_by' => 'users',
        'deleted_by' => 'users',
    ]);
});

test('the salary id is a unique index and the period columns are indexed', function () {
    $indexes = collect(Schema::getIndexes('salary_records'));

    expect($indexes->contains(fn ($index) => $index['columns'] === ['salary_id'] && $index['unique']))->toBeTrue()
        ->and($indexes->contains(fn ($index) => $index['columns'] === ['employee_id', 'pay_period_start', 'pay_period_end']))->toBeTrue();

    foreach (['pay_period_end', 'payment_status', 'payment_date'] as $column) {
        expect($indexes->contains(fn ($index) => $index['columns'] === [$column]))->toBeTrue();
    }
});

test('dates are plain dates and money is an exact decimal', function () {
    $columns = collect(Schema::getColumns('salary_records'))->keyBy('name');

    foreach (['pay_period_start', 'pay_period_end', 'payment_date'] as $name) {
        expect($columns[$name]['type_name'])->toBe('date');
    }

    foreach (['basic_salary', 'total_commission', 'allowance', 'deductions', 'net_salary'] as $name) {
        expect(in_array($columns[$name]['type_name'], ['decimal', 'numeric'], true))->toBeTrue();
    }
});

test('transactions are indexed by their payment time for salary queries', function () {
    $indexed = collect(Schema::getIndexes('service_transactions'))
        ->contains(fn ($index) => $index['columns'] === ['paid_at']);

    expect($indexed)->toBeTrue();
});

test('the model is linked to the salary_records table', function () {
    expect((new SalaryRecord)->getTable())->toBe('salary_records');
});

test('a salary record can be stored and retrieved with its employee and preparer', function () {
    $preparer = User::factory()->admin()->create(['name' => 'Owner']);
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $this->actingAs($preparer);

    SalaryRecord::create(salaryBasics([
        'employee_id' => $employee->id,
        'basic_salary' => 5000,
        'allowance' => 500,
        'deductions' => 200,
        'notes' => 'Late twice',
    ]));

    $found = SalaryRecord::where('salary_id', 'SAL-0001')->first();

    expect($found)->not->toBeNull()
        ->and($found->employee->full_name)->toBe('Maria Santos')
        ->and($found->preparer->name)->toBe('Owner')
        ->and($found->pay_period_start->format('Y-m-d'))->toBe('2026-11-01')
        ->and($found->pay_period_end->format('Y-m-d'))->toBe('2026-11-15')
        ->and($found->basic_salary)->toBe('5000.00')
        ->and($found->allowance)->toBe('500.00')
        ->and($found->deductions)->toBe('200.00')
        ->and($found->net_salary)->toBe('5300.00')
        ->and($found->notes)->toBe('Late twice')
        ->and($found->periodLabel())->toBe('Nov 1, 2026 to Nov 15, 2026');
});

test('a new record starts unpaid with zero commission, allowance and deductions', function () {
    $this->actingAs(User::factory()->admin()->create());

    $fresh = SalaryRecord::create(salaryBasics())->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($fresh->payment_date)->toBeNull()
        ->and($fresh->paid_by)->toBeNull()
        ->and($fresh->total_commission)->toBe('0.00')
        ->and($fresh->allowance)->toBe('0.00')
        ->and($fresh->deductions)->toBe('0.00')
        ->and($fresh->deleted_at)->toBeNull();
});

test('salary ids are generated in order', function () {
    $first = SalaryRecord::factory()->create();
    $second = SalaryRecord::factory()->create();
    $third = SalaryRecord::factory()->create();

    expect($first->salary_id)->toBe('SAL-0001')
        ->and($second->salary_id)->toBe('SAL-0002')
        ->and($third->salary_id)->toBe('SAL-0003');
});

test('numbering continues from the latest record and grows past four digits', function () {
    SalaryRecord::factory()->create(['salary_id' => 'SAL-0009']);
    expect(SalaryRecord::factory()->create()->salary_id)->toBe('SAL-0010');

    SalaryRecord::factory()->create(['salary_id' => 'SAL-9999']);
    expect(SalaryRecord::factory()->create()->salary_id)->toBe('SAL-10000');
});

test('salary ids must be unique', function () {
    SalaryRecord::factory()->create();

    expect(fn () => SalaryRecord::factory()->create(['salary_id' => 'SAL-0001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('numbering never reuses the number of a deleted record', function () {
    $this->actingAs(User::factory()->admin()->create());
    SalaryRecord::factory()->count(2)->create();
    $newest = SalaryRecord::factory()->create();

    $newest->deleteUnpaid();

    expect(SalaryRecord::factory()->create()->salary_id)->toBe('SAL-0004');
});

test('the system controlled fields cannot be set through mass assignment', function () {
    $me = User::factory()->admin()->create();
    $other = User::factory()->frontDesk()->create();
    $this->actingAs($me);

    $record = SalaryRecord::create(salaryBasics([
        'salary_id' => 'SAL-5000',
        'total_commission' => 999,
        'net_salary' => 999999,
        'payment_status' => 'paid',
        'payment_date' => '2026-11-20',
        'prepared_by' => $other->id,
        'paid_by' => $other->id,
        'deleted_by' => $other->id,
    ]));

    expect($record->salary_id)->toBe('SAL-0001')
        ->and($record->total_commission)->toBe('0.00')
        ->and($record->net_salary)->toBe('5000.00')
        ->and($record->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($record->payment_date)->toBeNull()
        ->and($record->prepared_by)->toBe($me->id)
        ->and($record->paid_by)->toBeNull()
        ->and($record->deleted_by)->toBeNull();
});

test('the signed in user is recorded as the one who prepared the record', function () {
    $user = User::factory()->admin()->create();
    $this->actingAs($user);

    $record = SalaryRecord::create(salaryBasics());

    expect($record->prepared_by)->toBe($user->id)
        ->and($record->preparer->is($user))->toBeTrue()
        ->and($user->preparedSalaryRecords)->toHaveCount(1);
});

test('a record cannot be saved without a user', function () {
    expect(fn () => SalaryRecord::create(salaryBasics()))->toThrow(QueryException::class);

    expect(SalaryRecord::count())->toBe(0);
});

test('a record needs an existing employee', function () {
    $this->actingAs(User::factory()->admin()->create());

    expect(fn () => SalaryRecord::create(salaryBasics(['employee_id' => null])))
        ->toThrow(DomainException::class, 'The employee is required.');

    expect(fn () => SalaryRecord::create(salaryBasics(['employee_id' => 99999])))
        ->toThrow(QueryException::class);
});

test('the net salary is basic plus commission plus allowance minus deductions', function () {
    $record = SalaryRecord::factory()->create([
        'basic_salary' => 10000,
        'total_commission' => '2500.50',
        'allowance' => 500,
        'deductions' => '300.25',
    ]);

    expect($record->net_salary)->toBe('12700.25')
        ->and($record->fresh()->net_salary)->toBe('12700.25');
});

test('the net salary is always recalculated and cannot be tampered with', function () {
    $record = SalaryRecord::factory()->create(['basic_salary' => 1000]);

    $record->forceFill(['net_salary' => 999999])->save();

    expect($record->fresh()->net_salary)->toBe('1000.00');

    $record->update(['allowance' => 250, 'deductions' => 100]);

    expect($record->fresh()->net_salary)->toBe('1150.00');
});

test('a commission only employee can have a basic salary of zero', function () {
    $record = SalaryRecord::factory()->withCommission(1500)->create(['basic_salary' => 0]);

    expect($record->net_salary)->toBe('1500.00');
});

test('money is added up to the exact centavo', function () {
    $record = SalaryRecord::factory()->create(['basic_salary' => '0.10', 'allowance' => '0.20']);

    expect($record->net_salary)->toBe('0.30');
});

test('the deductions cannot be more than the total earnings', function () {
    expect(fn () => SalaryRecord::factory()->create(['basic_salary' => 1000, 'deductions' => '1000.01']))
        ->toThrow(DomainException::class, 'The deductions cannot be more than the total earnings.');

    expect(SalaryRecord::factory()->create(['basic_salary' => 1000, 'deductions' => 1000])->net_salary)->toBe('0.00');
});

test('the amounts must be clean, non negative and fit the column', function () {
    foreach (['basic_salary', 'allowance', 'deductions'] as $field) {
        foreach ([-1, '-0.01', '10.005', 'abc', '100000000', '1,100'] as $bad) {
            expect(fn () => SalaryRecord::factory()->create([$field => $bad, 'basic_salary' => $field === 'basic_salary' ? $bad : 5000]))
                ->toThrow(DomainException::class);
        }
    }

    foreach (['basic_salary', 'total_commission', 'allowance', 'deductions'] as $field) {
        foreach ([null, ''] as $missing) {
            expect(fn () => SalaryRecord::factory()->create([$field => $missing]))
                ->toThrow(DomainException::class, 'is required.');
        }
    }

    expect(SalaryRecord::count())->toBe(0);

    expect(SalaryRecord::factory()->create(['basic_salary' => '99999999.99'])->net_salary)->toBe('99999999.99');
});

test('the net salary cannot be too large for the column', function () {
    expect(fn () => SalaryRecord::factory()->create(['basic_salary' => '99999999.99', 'allowance' => 1]))
        ->toThrow(DomainException::class, 'The net salary is too large.');
});

test('the pay period must have valid dates in the right order', function () {
    $this->actingAs(User::factory()->admin()->create());

    expect(fn () => SalaryRecord::create(salaryBasics(['pay_period_start' => null])))
        ->toThrow(DomainException::class, 'The pay period start date is required.');

    expect(fn () => SalaryRecord::create(salaryBasics(['pay_period_end' => null])))
        ->toThrow(DomainException::class, 'The pay period end date is required.');

    expect(fn () => SalaryRecord::create(salaryBasics(['pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-15'])))
        ->toThrow(DomainException::class, 'The pay period cannot end before it starts.');

    expect(fn () => SalaryRecord::create(salaryBasics(['pay_period_start' => '1999-12-31', 'pay_period_end' => '2000-01-15'])))
        ->toThrow(DomainException::class, 'The pay period start date is not valid.');

    expect(SalaryRecord::count())->toBe(0);

    SalaryRecord::create(salaryBasics(['pay_period_start' => '2026-11-10', 'pay_period_end' => '2026-11-10']));

    expect(SalaryRecord::count())->toBe(1);
});

test('a pay period cannot be longer than 366 days', function () {
    $this->actingAs(User::factory()->admin()->create());

    SalaryRecord::create(salaryBasics(['pay_period_start' => '2025-01-01', 'pay_period_end' => '2026-01-01']));

    expect(fn () => SalaryRecord::create(salaryBasics(['pay_period_start' => '2025-01-01', 'pay_period_end' => '2026-01-02'])))
        ->toThrow(DomainException::class, 'The pay period cannot be longer than 366 days.');

    expect(SalaryRecord::count())->toBe(1);
});

test('the same employee cannot have overlapping pay periods', function () {
    $employee = Employee::factory()->create();
    SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => '2026-11-01', 'pay_period_end' => '2026-11-15']);

    foreach ([['2026-11-15', '2026-11-30'], ['2026-10-25', '2026-11-01'], ['2026-11-05', '2026-11-10'], ['2026-10-01', '2026-12-01'], ['2026-11-01', '2026-11-15']] as [$start, $end]) {
        expect(fn () => SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => $start, 'pay_period_end' => $end]))
            ->toThrow(DomainException::class, 'SAL-0001');
    }

    expect(SalaryRecord::count())->toBe(1);

    SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-30']);
    SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => '2026-10-16', 'pay_period_end' => '2026-10-31']);

    expect(SalaryRecord::count())->toBe(3);
});

test('different employees can share the same pay period', function () {
    SalaryRecord::factory()->count(2)->create();

    expect(SalaryRecord::count())->toBe(2);
});

test('the period of a deleted record can be prepared again', function () {
    $this->actingAs(User::factory()->admin()->create());
    $employee = Employee::factory()->create();
    $first = SalaryRecord::factory()->create(['employee_id' => $employee->id]);

    $first->deleteUnpaid();

    $again = SalaryRecord::factory()->create(['employee_id' => $employee->id]);

    expect($again->salary_id)->toBe('SAL-0002');
});

test('changing a period to overlap another record is refused, and a record never clashes with itself', function () {
    $employee = Employee::factory()->create();
    $first = SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => '2026-11-01', 'pay_period_end' => '2026-11-15']);
    $second = SalaryRecord::factory()->create(['employee_id' => $employee->id, 'pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-30']);

    expect(fn () => $second->update(['pay_period_start' => '2026-11-10']))
        ->toThrow(DomainException::class, 'overlaps');

    $first->update(['allowance' => 100]);
    $first->update(['pay_period_end' => '2026-11-14']);

    expect($first->fresh()->allowance)->toBe('100.00')
        ->and($first->fresh()->pay_period_end->format('Y-m-d'))->toBe('2026-11-14');
});

test('a paid record needs a payment date and who paid it', function () {
    $payer = User::factory()->admin()->create();

    expect(fn () => SalaryRecord::factory()->create(['payment_status' => 'paid', 'payment_date' => null, 'paid_by' => $payer->id]))
        ->toThrow(DomainException::class, 'A paid salary record needs a payment date.');

    expect(fn () => SalaryRecord::factory()->create(['payment_status' => 'paid', 'payment_date' => '2026-11-20', 'paid_by' => null]))
        ->toThrow(DomainException::class, 'A paid salary record needs to know who paid it.');

    expect(SalaryRecord::count())->toBe(0);
});

test('an unpaid record never keeps a payment date or a payer', function () {
    $payer = User::factory()->admin()->create();

    $record = SalaryRecord::factory()->create(['payment_status' => 'unpaid', 'payment_date' => '2026-11-20', 'paid_by' => $payer->id]);

    expect($record->fresh()->payment_date)->toBeNull()
        ->and($record->fresh()->paid_by)->toBeNull();
});

test('the payment date cannot be in the future or before the pay period starts', function () {
    $payer = User::factory()->admin()->create();

    expect(fn () => SalaryRecord::factory()->create(['payment_status' => 'paid', 'payment_date' => '2026-12-06', 'paid_by' => $payer->id]))
        ->toThrow(DomainException::class, 'The payment date cannot be in the future.');

    expect(fn () => SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['payment_status' => 'paid', 'payment_date' => '2026-10-31', 'paid_by' => $payer->id]))
        ->toThrow(DomainException::class, 'The payment date cannot be before the pay period starts.');

    expect(SalaryRecord::count())->toBe(0);

    expect(SalaryRecord::factory()->paid()->create()->fresh()->payment_date->format('Y-m-d'))->toBe('2026-12-05');
});

test('an unpaid record can be marked paid by the system', function () {
    $payer = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create();

    $record->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-11-20', 'paid_by' => $payer->id])->save();

    $fresh = $record->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->isPaid())->toBeTrue()
        ->and($fresh->payment_date->format('Y-m-d'))->toBe('2026-11-20')
        ->and($fresh->payer->is($payer))->toBeTrue();
});

test('a paid record cannot be set back to unpaid', function () {
    $record = SalaryRecord::factory()->paid()->create();

    expect(fn () => $record->forceFill(['payment_status' => 'unpaid'])->save())
        ->toThrow(DomainException::class, 'A paid salary record cannot be set back to unpaid.');

    $fresh = $record->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date)->not->toBeNull()
        ->and($fresh->paid_by)->not->toBeNull();
});

test('the scopes pick out paid, unpaid and overlapping records', function () {
    $unpaid = SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create();
    $paid = SalaryRecord::factory()->paid()->forPeriod('2026-10-01', '2026-10-15')->create();

    expect(SalaryRecord::unpaid()->pluck('id')->all())->toBe([$unpaid->id])
        ->and(SalaryRecord::paid()->pluck('id')->all())->toBe([$paid->id])
        ->and(SalaryRecord::overlapping('2026-11-10', '2026-11-20')->pluck('id')->all())->toBe([$unpaid->id])
        ->and(SalaryRecord::overlapping('2026-09-01', '2026-12-31')->count())->toBe(2)
        ->and(SalaryRecord::overlapping('2026-11-16', '2026-11-30')->count())->toBe(0);
});

test('an unpaid record can be deleted and is only hidden, with who deleted it', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $record = SalaryRecord::factory()->create();

    $record->deleteUnpaid();

    expect(SalaryRecord::count())->toBe(0)
        ->and(SalaryRecord::withTrashed()->count())->toBe(1)
        ->and($record->deleted_at)->not->toBeNull()
        ->and($record->deleted_by)->toBe($admin->id)
        ->and($record->deleter->is($admin))->toBeTrue();
});

test('a paid record can never be deleted', function () {
    $this->actingAs(User::factory()->admin()->create());
    $record = SalaryRecord::factory()->paid()->create();

    expect(fn () => $record->deleteUnpaid())->toThrow(DomainException::class, 'A paid salary record cannot be deleted.');
    expect(fn () => $record->delete())->toThrow(DomainException::class, 'A paid salary record cannot be deleted.');

    expect(SalaryRecord::count())->toBe(1)
        ->and($record->fresh()->deleted_by)->toBeNull();
});

test('a payment recorded elsewhere is noticed before deleting', function () {
    $this->actingAs(User::factory()->admin()->create());
    $stale = SalaryRecord::factory()->create();

    SalaryRecord::find($stale->id)->forceFill([
        'payment_status' => 'paid',
        'payment_date' => '2026-11-20',
        'paid_by' => User::factory()->create()->id,
    ])->save();

    expect($stale->payment_status)->toBe(PaymentStatus::Unpaid);
    expect(fn () => $stale->deleteUnpaid())->toThrow(DomainException::class);

    expect(SalaryRecord::count())->toBe(1);
});

test('a record cannot be deleted twice and is never permanently removed', function () {
    $this->actingAs(User::factory()->admin()->create());
    $record = SalaryRecord::factory()->create();

    expect(fn () => $record->forceDelete())->toThrow(DomainException::class, 'never permanently removed');

    $record->deleteUnpaid();

    expect(fn () => $record->deleteUnpaid())->toThrow(ModelNotFoundException::class);
});

test('employees and users are linked to their salary records and cannot be separated', function () {
    $employee = Employee::factory()->create();
    $preparer = User::factory()->admin()->create();
    $payer = User::factory()->admin()->create();
    $deleter = User::factory()->admin()->create();

    $older = SalaryRecord::factory()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $employee->id, 'prepared_by' => $preparer->id]);
    $newer = SalaryRecord::factory()->paid()->forPeriod('2026-11-01', '2026-11-15')->create([
        'employee_id' => $employee->id, 'prepared_by' => $preparer->id, 'paid_by' => $payer->id,
    ]);

    expect($newer->employee->is($employee))->toBeTrue()
        ->and($newer->payer->is($payer))->toBeTrue()
        ->and($employee->salaryRecords->pluck('id')->all())->toBe([$newer->id, $older->id])
        ->and($preparer->preparedSalaryRecords)->toHaveCount(2);

    $this->actingAs($deleter);
    $older->deleteUnpaid();

    expect(fn () => $employee->delete())->toThrow(QueryException::class);
    expect(fn () => $preparer->delete())->toThrow(QueryException::class);
    expect(fn () => $payer->delete())->toThrow(QueryException::class);
    expect(fn () => $deleter->delete())->toThrow(QueryException::class);
});

test('salary records are looked up by their salary id in urls', function () {
    SalaryRecord::factory()->create();

    expect((new SalaryRecord)->getRouteKeyName())->toBe('salary_id')
        ->and(SalaryRecord::where('salary_id', 'SAL-0001')->exists())->toBeTrue();
});

test('mysql also refuses bad rows that bypass the model', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('The CHECK constraints are only added on MySQL and MariaDB.');
    }

    expect(fn () => DB::table('salary_records')->insert(salaryRawRow(['pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-15'])))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('salary_records')->insert(salaryRawRow(['net_salary' => 9999])))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('salary_records')->insert(salaryRawRow(['payment_status' => 'paid', 'payment_date' => null])))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('salary_records')->insert(salaryRawRow(['payment_status' => 'unpaid', 'payment_date' => '2026-11-20'])))
        ->toThrow(QueryException::class);

    DB::table('salary_records')->insert(salaryRawRow());

    expect(DB::table('salary_records')->count())->toBe(1);
});