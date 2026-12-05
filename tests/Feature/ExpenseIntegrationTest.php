<?php

use App\Livewire\Expenses\Create as AddExpensePage;
use App\Livewire\Expenses\Edit as EditExpensePage;
use App\Livewire\Expenses\Index as ExpenseListPage;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function fxAdd(User $user, array $values = [])
{
    $values = array_merge([
        'expense_date' => now()->format('Y-m-d'),
        'category' => 'laundry',
        'description' => 'Test expense',
        'amount' => '100',
        'payment_status' => 'paid',
        'payment_date' => now()->format('Y-m-d'),
    ], $values);

    $component = Livewire::actingAs($user)->test(AddExpensePage::class);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

function fxList(User $user)
{
    return Livewire::actingAs($user)->test(ExpenseListPage::class);
}

function fxEdit(User $user, Expense $expense)
{
    return Livewire::actingAs($user)->test(EditExpensePage::class, ['expense' => $expense]);
}

function fxExpense(array $attributes = [], ?User $by = null): Expense
{
    return Expense::factory()->create(array_merge([
        'recorded_by' => ($by ?? User::factory()->frontDesk()->create())->id,
    ], $attributes));
}

// Inserts a row straight into the table, bypassing the model's safety net.
function fxRawExpense(array $overrides = []): void
{
    $user = User::query()->first() ?? User::factory()->create();

    DB::table('expenses')->insert(array_merge([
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
    ], $overrides));
}

// MySQL's own CHECK constraints refuse some bad rows before the check command sees them.
function fxSkipOnMysql(): void
{
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        test()->markTestSkipped('MySQL refuses this bad row by itself, which is the intended protection.');
    }
}

test('the whole expenses workflow works from beginning to end', function () {
    $this->travelTo(Carbon::parse('2026-11-30 15:00:00'));

    $desk = User::factory()->frontDesk()->create(['name' => 'Maria Santos']);
    $otherDesk = User::factory()->frontDesk()->create(['name' => 'Ana Reyes']);
    $admin = User::factory()->admin()->create(['name' => 'Owner']);

    // 1. Four expenses are recorded by three different people.
    fxAdd($desk, ['expense_date' => '2026-11-05', 'description' => 'Towels and robes laundry', 'amount' => '₱1,200.50', 'payment_date' => '2026-11-05'])->assertHasNoErrors();
    fxAdd($desk, ['expense_date' => '2026-11-20', 'description' => 'Linen laundry', 'amount' => '800', 'payment_status' => 'unpaid'])->assertHasNoErrors();
    fxAdd($otherDesk, ['expense_date' => '2026-10-31', 'description' => 'October laundry', 'amount' => '500', 'payment_date' => '2026-10-31'])->assertHasNoErrors();
    fxAdd($admin, ['expense_date' => '2026-11-12', 'category' => 'utilities', 'description' => 'Electricity bill', 'amount' => '6,500', 'payment_status' => 'unpaid'])->assertHasNoErrors();

    expect(Expense::orderBy('id')->pluck('expense_id')->all())->toBe(['EXP-0001', 'EXP-0002', 'EXP-0003', 'EXP-0004'])
        ->and(Expense::orderBy('id')->pluck('recorded_by')->all())->toBe([$desk->id, $desk->id, $otherDesk->id, $admin->id]);

    // 2. A bad entry saves nothing.
    fxAdd($desk, ['amount' => '0'])->assertHasErrors(['amount']);

    expect(Expense::count())->toBe(4);

    // 3. The owner sees everything, and each front desk person only their own.
    fxList($admin)
        ->assertSee('4 expenses recorded')
        ->assertSee('Total of all expenses')
        ->assertSee('₱9,000.50')
        ->assertSee('Electricity bill')
        ->assertSee('October laundry');

    fxList($desk)
        ->assertSee('2 expenses recorded by you')
        ->assertSee('Total of all your expenses')
        ->assertSee('₱2,000.50')
        ->assertSee('Linen laundry')
        ->assertDontSee('Electricity bill')
        ->assertDontSee('October laundry');

    // 4. Laundry within November: filtered list, count and total.
    fxList($admin)
        ->set('categoryFilter', 'laundry')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Showing 2 of 4 expenses')
        ->assertSee('Towels and robes laundry')
        ->assertSee('Linen laundry')
        ->assertDontSee('October laundry')
        ->assertDontSee('Electricity bill')
        ->assertSee('Total of matching expenses')
        ->assertSee('₱2,000.50')
        ->assertSee('₱800.00 of this is unpaid');

    // 5. Search by ID and by description.
    fxList($admin)->set('search', 'EXP-0004')->assertSee('Electricity bill')->assertDontSee('Linen laundry');
    fxList($admin)->set('search', 'robes')->assertSee('Towels and robes laundry')->assertDontSee('Linen laundry');

    // 6. Viewing: the owner opens anything, front desk only their own.
    $this->actingAs($admin)->get('/expenses/EXP-0001')->assertOk()->assertSee('Maria Santos')->assertSee('₱1,200.50');
    $this->actingAs($desk)->get('/expenses/EXP-0001')->assertOk();
    $this->actingAs($desk)->get('/expenses/EXP-0003')->assertForbidden();
    $this->actingAs($desk)->get('/expenses/EXP-0004')->assertForbidden();

    // 7. Front desk cannot edit.
    $this->actingAs($desk)->get('/expenses/EXP-0002/edit')->assertForbidden();
    fxEdit($desk, Expense::where('expense_id', 'EXP-0002')->first())->assertForbidden();

    // 8. The owner corrects an expense: same record, same recorder, same ID, no duplicate.
    fxEdit($admin, Expense::where('expense_id', 'EXP-0002')->first())
        ->set('description', 'Linen and spa laundry')->set('amount', '850.25')
        ->call('save')->assertHasNoErrors();

    $corrected = Expense::where('expense_id', 'EXP-0002')->first();

    expect(Expense::count())->toBe(4)
        ->and($corrected->amount)->toBe('850.25')
        ->and($corrected->description)->toBe('Linen and spa laundry')
        ->and($corrected->recorded_by)->toBe($desk->id)
        ->and($corrected->recorder->name)->toBe('Maria Santos');

    // 9. The unpaid expense is paid.
    fxEdit($admin, $corrected->fresh())
        ->set('payment_status', 'paid')->set('payment_date', '2026-11-25')
        ->call('save')->assertHasNoErrors();

    expect(session('status'))->toBe('EXP-0002 was updated and marked as paid.')
        ->and($corrected->fresh()->payment_date->format('Y-m-d'))->toBe('2026-11-25');

    // 10. A paid expense can never be deleted.
    fxEdit($admin, $corrected->fresh())->call('delete')->assertSee('A paid expense cannot be deleted.');

    expect(Expense::count())->toBe(4);

    // 11. An unpaid expense can be deleted by the owner: hidden, with who did it.
    fxEdit($admin, Expense::where('expense_id', 'EXP-0004')->first())->call('delete')->assertRedirect(route('expenses.index'));

    expect(Expense::count())->toBe(3)
        ->and(Expense::withTrashed()->count())->toBe(4)
        ->and(Expense::withTrashed()->where('expense_id', 'EXP-0004')->value('deleted_by'))->toBe($admin->id);

    $this->actingAs($admin)->get('/expenses/EXP-0004')->assertNotFound();

    fxList($admin)
        ->assertSee('3 expenses recorded')
        ->assertDontSee('Electricity bill')
        ->assertSee('₱2,550.75');

    // 12. The deleted number is never given out again.
    fxAdd($desk, ['category' => 'supplies', 'description' => 'Supplies restock', 'amount' => '300'])->assertHasNoErrors();

    expect(Expense::withTrashed()->orderBy('id')->pluck('expense_id')->all())
        ->toBe(['EXP-0001', 'EXP-0002', 'EXP-0003', 'EXP-0004', 'EXP-0005']);

    // 13. Reports can read the spending by its actual expense date.
    expect(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))->toBe(235075)
        ->and(Expense::sumCents(Expense::spentBetween('2026-10-01', '2026-10-31')))->toBe(50000)
        ->and(Expense::sumCents(Expense::where('category', 'laundry')->spentBetween('2026-11-01', '2026-11-30')))->toBe(205075);

    // 14. The list shows the same total as that reporting query.
    fxList($admin)
        ->set('categoryFilter', 'laundry')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('₱2,050.75');

    // 15. The data is consistent and ready for reporting.
    $this->artisan('expenses:verify')
        ->expectsOutputToContain('The expenses data is consistent and ready for reporting.')
        ->assertSuccessful();
});

test('every expenses page follows the application permission rules', function () {
    $desk = User::factory()->frontDesk()->create();
    $other = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $mine = fxExpense([], $desk)->expense_id;
    $theirs = fxExpense([], $other)->expense_id;

    $pages = [
        // [url, front desk status, admin status]
        ['/expenses', 200, 200],
        ['/expenses/create', 200, 200],
        ["/expenses/{$mine}", 200, 200],
        ["/expenses/{$theirs}", 403, 200],
        ["/expenses/{$mine}/edit", 403, 200],
        ["/expenses/{$theirs}/edit", 403, 200],
        ['/expenses/EXP-9999', 404, 404],
        ['/expenses/EXP-9999/edit', 404, 404],
        ['/expenses/abc', 404, 404],
    ];

    foreach ($pages as [$url]) {
        if (str_ends_with($url, '/abc')) {
            // A malformed address matches no route at all, so even a guest gets a 404.
            $this->get($url)->assertNotFound();
        } else {
            $this->get($url)->assertRedirect('/login');
        }
    }

    foreach ($pages as [$url, $deskStatus]) {
        $this->actingAs($desk)->get($url)->assertStatus($deskStatus);
    }

    foreach ($pages as [$url, , $adminStatus]) {
        $this->actingAs($admin)->get($url)->assertStatus($adminStatus);
    }
});

test('the expenses components refuse the wrong users when called directly', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = fxExpense([], $desk);

    Livewire::test(AddExpensePage::class)->assertForbidden();
    Livewire::test(ExpenseListPage::class)->assertForbidden();
    Livewire::test(EditExpensePage::class, ['expense' => $expense])->assertForbidden();

    Livewire::actingAs($desk)->test(AddExpensePage::class)->assertOk();
    Livewire::actingAs($desk)->test(ExpenseListPage::class)->assertOk();
    Livewire::actingAs($desk)->test(EditExpensePage::class, ['expense' => $expense])->assertForbidden();

    Livewire::actingAs($admin)->test(EditExpensePage::class, ['expense' => $expense])->assertOk();
});

test('every expenses page uses the shared layout and both roles see the sidebar link', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = fxExpense([], $desk);

    foreach ([$desk, $admin] as $user) {
        foreach (['/expenses', '/expenses/create', "/expenses/{$expense->expense_id}"] as $url) {
            $this->actingAs($user)->get($url)
                ->assertOk()
                ->assertSee('Vitality Spa')
                ->assertSee(route('expenses.index'), false);
        }
    }

    $this->actingAs($admin)->get("/expenses/{$expense->expense_id}/edit")
        ->assertOk()
        ->assertSee('Vitality Spa');
});

test('users and expenses are linked in both directions and cannot be separated', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $expense = fxExpense(['description' => 'Linked expense'], $desk);

    expect($expense->recorder->is($desk))->toBeTrue()
        ->and($desk->recordedExpenses->pluck('id')->all())->toBe([$expense->id]);

    $expense->deleteUnpaid();

    expect($expense->deleter->is($admin))->toBeTrue();
    expect(fn () => $desk->delete())->toThrow(\Illuminate\Database\QueryException::class);
    expect(fn () => $admin->delete())->toThrow(\Illuminate\Database\QueryException::class);
});

test('expense identifiers follow the same convention as the other modules', function () {
    $this->actingAs(User::factory()->admin()->create());

    $first = fxExpense();
    $second = fxExpense();

    expect($first->expense_id)->toMatch('/^EXP-\d{4}$/')
        ->and($first->expense_id)->toBe('EXP-0001')
        ->and($second->expense_id)->toBe('EXP-0002')
        ->and($first->getRouteKeyName())->toBe('expense_id')
        ->and(Expense::ID_PREFIX)->toBe('EXP-')
        ->and(Expense::ID_MIN_DIGITS)->toBe(4);

    $second->deleteUnpaid();

    expect(fxExpense()->expense_id)->toBe('EXP-0003');
});

test('the list runs the same number of queries however many expenses match, with or without filters', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function (string $url) use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get($url)->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    Expense::factory()->count(3)->create(['category' => 'laundry']);
    $smallPlain = $countQueries('/expenses');
    $smallFiltered = $countQueries('/expenses?category=laundry&search=exp');

    Expense::factory()->count(12)->create(['category' => 'laundry']);

    expect($countQueries('/expenses'))->toBe($smallPlain)
        ->and($countQueries('/expenses?category=laundry&search=exp'))->toBe($smallFiltered);
});

test('the consistency check passes on an empty table and on healthy data', function () {
    $this->artisan('expenses:verify')
        ->expectsOutputToContain('The expenses data is consistent and ready for reporting.')
        ->assertSuccessful();

    $this->actingAs(User::factory()->admin()->create());

    Expense::factory()->count(3)->create();
    Expense::factory()->paid()->create();
    Expense::factory()->create()->deleteUnpaid();

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Every expense ID is in the EXP-0001 format')
        ->expectsOutputToContain('Expense numbers are continuous')
        ->expectsOutputToContain('The expenses data is consistent and ready for reporting.')
        ->assertSuccessful();
});

test('the consistency check reports a malformed expense id', function () {
    fxRawExpense(['expense_id' => 'EXPENSE-7']);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Expense IDs that are not in the EXP-0001 format: 1')
        ->assertFailed();
});

test('the consistency check reports missing expense numbers', function () {
    fxRawExpense(['expense_id' => 'EXP-0001']);
    fxRawExpense(['expense_id' => 'EXP-0003']);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Expense numbers are not continuous: expected EXP-0002 but found EXP-0003')
        ->assertFailed();
});

test('the consistency check reports inconsistent dates', function () {
    fxRawExpense([
        'expense_id' => 'EXP-0001',
        'expense_date' => now()->format('Y-m-d'),
        'payment_status' => 'paid',
        'payment_date' => now()->subDay()->format('Y-m-d'),
    ]);
    fxRawExpense(['expense_id' => 'EXP-0002', 'expense_date' => now()->addDay()->format('Y-m-d')]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Payments dated before the expense date: 1')
        ->expectsOutputToContain('Expenses dated in the future: 1')
        ->assertFailed();
});

test('the consistency check reports a paid expense that was deleted', function () {
    $user = User::factory()->admin()->create();
    fxRawExpense([
        'payment_status' => 'paid',
        'payment_date' => now()->format('Y-m-d'),
        'deleted_at' => now(),
        'deleted_by' => $user->id,
    ]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Deleted expenses that were already paid: 1')
        ->assertFailed();
});

test('the consistency check reports a deleted expense with no record of who deleted it', function () {
    fxRawExpense(['deleted_at' => now(), 'deleted_by' => null]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Deleted expenses with no record of who deleted them: 1')
        ->assertFailed();
});

test('the consistency check reports a paid expense with no payment date', function () {
    fxSkipOnMysql();
    fxRawExpense(['payment_status' => 'paid', 'payment_date' => null]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Paid expenses with no payment date: 1')
        ->assertFailed();
});

test('the consistency check reports an unpaid expense with a payment date', function () {
    fxSkipOnMysql();
    fxRawExpense(['payment_status' => 'unpaid', 'payment_date' => now()->format('Y-m-d')]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Unpaid expenses that have a payment date: 1')
        ->assertFailed();
});

test('the consistency check reports an amount of zero', function () {
    fxSkipOnMysql();
    fxRawExpense(['amount' => 0]);

    $this->artisan('expenses:verify')
        ->expectsOutputToContain('Expenses with an amount of zero or less: 1')
        ->assertFailed();
});