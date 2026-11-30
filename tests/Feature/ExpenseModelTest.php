<?php

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function expenseFkTargets(): array
{
    return collect(Schema::getForeignKeys('expenses'))
        ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']])
        ->all();
}

function expenseBasics(array $overrides = []): array
{
    return array_merge([
        'expense_date' => now()->format('Y-m-d'),
        'description' => 'Monthly laundry',
        'category' => 'laundry',
        'amount' => 1200,
    ], $overrides);
}

test('the expenses table has the expected columns', function () {
    expect(Schema::hasColumns('expenses', [
        'id', 'expense_id', 'expense_date', 'description', 'category', 'amount',
        'payment_status', 'payment_date', 'recorded_by', 'deleted_at', 'deleted_by',
        'created_at', 'updated_at',
    ]))->toBeTrue();
});

test('the table links the user columns to users', function () {
    expect(expenseFkTargets())->toEqual(['recorded_by' => 'users', 'deleted_by' => 'users']);
});

test('the expense id is a unique index', function () {
    $unique = collect(Schema::getIndexes('expenses'))
        ->contains(fn ($index) => $index['columns'] === ['expense_id'] && $index['unique']);

    expect($unique)->toBeTrue();
});

test('the model is linked to the expenses table', function () {
    expect((new Expense)->getTable())->toBe('expenses');
});

test('an expense can be stored and retrieved with all its fields', function () {
    $user = User::factory()->frontDesk()->create();
    $this->actingAs($user);
    $spent = now()->subDays(5)->format('Y-m-d');
    $paid = now()->subDays(3)->format('Y-m-d');

    Expense::create(expenseBasics([
        'expense_date' => $spent,
        'amount' => 1200.5,
        'payment_status' => 'paid',
        'payment_date' => $paid,
    ]));

    $found = Expense::where('expense_id', 'EXP-0001')->first();

    expect($found)->not->toBeNull()
        ->and($found->expense_date->format('Y-m-d'))->toBe($spent)
        ->and($found->description)->toBe('Monthly laundry')
        ->and($found->category)->toBe(ExpenseCategory::Laundry)
        ->and($found->amount)->toBe('1200.50')
        ->and($found->payment_status)->toBe(PaymentStatus::Paid)
        ->and($found->payment_date->format('Y-m-d'))->toBe($paid);
});

test('a new expense is unpaid with no payment date by default', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    $fresh = Expense::create(expenseBasics())->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($fresh->payment_date)->toBeNull()
        ->and($fresh->deleted_at)->toBeNull()
        ->and($fresh->deleted_by)->toBeNull();
});

test('expense ids are generated in order', function () {
    $first = Expense::factory()->create();
    $second = Expense::factory()->create();
    $third = Expense::factory()->create();

    expect($first->expense_id)->toBe('EXP-0001')
        ->and($second->expense_id)->toBe('EXP-0002')
        ->and($third->expense_id)->toBe('EXP-0003');
});

test('numbering continues from the latest expense and grows past four digits', function () {
    Expense::factory()->create(['expense_id' => 'EXP-0009']);
    expect(Expense::factory()->create()->expense_id)->toBe('EXP-0010');

    Expense::factory()->create(['expense_id' => 'EXP-9999']);
    expect(Expense::factory()->create()->expense_id)->toBe('EXP-10000');
});

test('expense ids must be unique', function () {
    Expense::factory()->create();

    expect(fn () => Expense::factory()->create(['expense_id' => 'EXP-0001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('numbering never reuses the number of a deleted expense', function () {
    $this->actingAs(User::factory()->admin()->create());
    Expense::factory()->count(2)->create();
    $newest = Expense::factory()->create();

    $newest->deleteUnpaid();

    expect(Expense::factory()->create()->expense_id)->toBe('EXP-0004');
});

test('the id and the user columns cannot be set through mass assignment', function () {
    $me = User::factory()->frontDesk()->create();
    $other = User::factory()->admin()->create();
    $this->actingAs($me);

    $expense = Expense::create(expenseBasics([
        'expense_id' => 'EXP-5000',
        'recorded_by' => $other->id,
        'deleted_by' => $other->id,
    ]));

    expect($expense->expense_id)->toBe('EXP-0001')
        ->and($expense->recorded_by)->toBe($me->id)
        ->and($expense->deleted_by)->toBeNull();
});

test('the signed in user is recorded as the one who recorded the expense', function () {
    $user = User::factory()->frontDesk()->create();
    $this->actingAs($user);

    $expense = Expense::create(expenseBasics());

    expect($expense->recorded_by)->toBe($user->id)
        ->and($expense->recorder->is($user))->toBeTrue()
        ->and($user->recordedExpenses)->toHaveCount(1);
});

test('an expense cannot be saved without a user', function () {
    expect(fn () => Expense::create(expenseBasics()))->toThrow(QueryException::class);

    expect(Expense::count())->toBe(0);
});

test('the amount must be greater than zero, with at most two decimals, and fit the column', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    foreach ([0, '0.00', -5, '-0.01', '10.005', 'abc', '', null, '100000000', '1,100'] as $bad) {
        expect(fn () => Expense::create(expenseBasics(['amount' => $bad])))->toThrow(DomainException::class);
    }

    expect(Expense::count())->toBe(0);

    Expense::create(expenseBasics(['amount' => '99999999.99']));
    Expense::create(expenseBasics(['amount' => '0.01']));

    expect(Expense::orderBy('id')->pluck('amount')->all())->toBe(['99999999.99', '0.01']);
});

test('money keeps two decimal places', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    Expense::create(expenseBasics(['amount' => 1100.5]));
    Expense::create(expenseBasics(['amount' => '33.35']));
    Expense::create(expenseBasics(['amount' => 850]));

    expect(Expense::orderBy('id')->pluck('amount')->all())->toBe(['1100.50', '33.35', '850.00']);
});

test('the description is required', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    foreach (['', '   ', null] as $bad) {
        expect(fn () => Expense::create(expenseBasics(['description' => $bad])))->toThrow(DomainException::class);
    }
});

test('the category must be one of the listed categories', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    expect(fn () => Expense::create(expenseBasics(['category' => 'nonsense'])))->toThrow(ValueError::class);

    expect(collect(ExpenseCategory::cases())->map->value->all())->toBe([
        'laundry', 'utilities', 'supplies', 'rent', 'repairs_maintenance', 'marketing', 'transportation', 'other',
    ])->and(ExpenseCategory::RepairsMaintenance->label())->toBe('Repairs & Maintenance');
});

test('a paid expense needs a payment date', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    expect(fn () => Expense::create(expenseBasics(['payment_status' => 'paid'])))
        ->toThrow(DomainException::class, 'A paid expense needs a payment date.');

    expect(Expense::count())->toBe(0);
});

test('an unpaid expense never keeps a payment date', function () {
    $this->actingAs(User::factory()->frontDesk()->create());

    $expense = Expense::create(expenseBasics(['payment_status' => 'unpaid', 'payment_date' => now()->format('Y-m-d')]));

    expect($expense->fresh()->payment_date)->toBeNull();
});

test('dates cannot be in the future and a payment cannot come before the expense', function () {
    $this->actingAs(User::factory()->frontDesk()->create());
    $tomorrow = now()->addDay()->format('Y-m-d');
    $today = now()->format('Y-m-d');

    expect(fn () => Expense::create(expenseBasics(['expense_date' => $tomorrow])))
        ->toThrow(DomainException::class, 'The expense date cannot be in the future.');

    expect(fn () => Expense::create(expenseBasics(['payment_status' => 'paid', 'payment_date' => $tomorrow])))
        ->toThrow(DomainException::class, 'The payment date cannot be in the future.');

    expect(fn () => Expense::create(expenseBasics([
        'expense_date' => now()->subDays(2)->format('Y-m-d'),
        'payment_status' => 'paid',
        'payment_date' => now()->subDays(5)->format('Y-m-d'),
    ])))->toThrow(DomainException::class, 'The payment date cannot be before the expense date.');

    expect(Expense::count())->toBe(0);

    Expense::create(expenseBasics(['expense_date' => $today, 'payment_status' => 'paid', 'payment_date' => $today]));

    expect(Expense::count())->toBe(1);
});

test('an unpaid expense can be marked as paid with a date', function () {
    $expense = Expense::factory()->create();

    $expense->update(['payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    $fresh = $expense->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date->format('Y-m-d'))->toBe(now()->format('Y-m-d'));
});

test('a paid expense cannot be set back to unpaid', function () {
    $expense = Expense::factory()->paid()->create();

    expect(fn () => $expense->update(['payment_status' => 'unpaid']))
        ->toThrow(DomainException::class, 'A paid expense cannot be set back to unpaid.');

    $fresh = $expense->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date)->not->toBeNull();
});

test('the details of a paid expense can still be corrected', function () {
    $expense = Expense::factory()->paid()->create(['amount' => 1000]);

    $expense->update(['description' => 'Corrected description', 'amount' => '1250.75', 'category' => 'supplies']);

    $fresh = $expense->fresh();

    expect($fresh->description)->toBe('Corrected description')
        ->and($fresh->amount)->toBe('1250.75')
        ->and($fresh->category)->toBe(ExpenseCategory::Supplies)
        ->and($fresh->payment_status)->toBe(PaymentStatus::Paid);
});

test('the paid and unpaid scopes pick out the right expenses', function () {
    $unpaid = Expense::factory()->create();
    $paid = Expense::factory()->paid()->create();

    expect(Expense::unpaid()->pluck('id')->all())->toBe([$unpaid->id])
        ->and(Expense::paid()->pluck('id')->all())->toBe([$paid->id]);
});

test('an unpaid expense can be deleted and is only hidden, with who deleted it', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $expense = Expense::factory()->create();

    $expense->deleteUnpaid();

    expect(Expense::count())->toBe(0)
        ->and(Expense::withTrashed()->count())->toBe(1)
        ->and($expense->deleted_at)->not->toBeNull()
        ->and($expense->deleted_by)->toBe($admin->id)
        ->and($expense->deleter->is($admin))->toBeTrue();
});

test('a plain delete also records who deleted the expense', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $expense = Expense::factory()->create();

    $expense->delete();

    expect(Expense::withTrashed()->first()->deleted_by)->toBe($admin->id);
});

test('a paid expense can never be deleted', function () {
    $this->actingAs(User::factory()->admin()->create());
    $expense = Expense::factory()->paid()->create();

    expect(fn () => $expense->deleteUnpaid())->toThrow(DomainException::class, 'A paid expense cannot be deleted.');
    expect(fn () => $expense->delete())->toThrow(DomainException::class, 'A paid expense cannot be deleted.');

    expect(Expense::count())->toBe(1)
        ->and($expense->fresh()->deleted_by)->toBeNull();
});

test('a payment recorded elsewhere is noticed before deleting', function () {
    $this->actingAs(User::factory()->admin()->create());
    $stale = Expense::factory()->create();

    Expense::find($stale->id)->update(['payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    expect($stale->payment_status)->toBe(PaymentStatus::Unpaid);
    expect(fn () => $stale->deleteUnpaid())->toThrow(DomainException::class);

    expect(Expense::count())->toBe(1);
});

test('an expense cannot be deleted twice', function () {
    $this->actingAs(User::factory()->admin()->create());
    $expense = Expense::factory()->create();

    $expense->deleteUnpaid();

    expect(fn () => $expense->deleteUnpaid())->toThrow(ModelNotFoundException::class);
});

test('expenses are never permanently removed', function () {
    $expense = Expense::factory()->create();

    expect(fn () => $expense->forceDelete())->toThrow(DomainException::class, 'never permanently removed');

    expect(Expense::count())->toBe(1);
});

test('a user who recorded or deleted an expense cannot be deleted', function () {
    $recorder = User::factory()->frontDesk()->create();
    $deleter = User::factory()->admin()->create();
    $expense = Expense::factory()->create(['recorded_by' => $recorder->id]);

    expect(fn () => $recorder->delete())->toThrow(QueryException::class);

    $this->actingAs($deleter);
    $expense->deleteUnpaid();

    expect(fn () => $deleter->delete())->toThrow(QueryException::class);
});

test('mysql also refuses bad rows that bypass the model', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('The CHECK constraints are only added on MySQL and MariaDB.');
    }

    $user = User::factory()->create();
    $row = [
        'expense_id' => 'EXP-0001',
        'expense_date' => now()->format('Y-m-d'),
        'description' => 'Raw row',
        'category' => 'other',
        'amount' => 100,
        'payment_status' => 'unpaid',
        'payment_date' => null,
        'recorded_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    expect(fn () => DB::table('expenses')->insert(array_merge($row, ['amount' => 0])))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('expenses')->insert(array_merge($row, ['payment_status' => 'paid'])))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('expenses')->insert(array_merge($row, ['payment_date' => now()->format('Y-m-d')])))
        ->toThrow(QueryException::class);

    DB::table('expenses')->insert($row);

    expect(DB::table('expenses')->count())->toBe(1);
});