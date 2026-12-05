<?php

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Livewire\Expenses\Edit as EditExpense;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function changeExpense(User $user, Expense $expense, array $values = [])
{
    $component = Livewire::actingAs($user)->test(EditExpense::class, ['expense' => $expense]);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

function editableExpense(array $overrides = [], ?User $by = null): Expense
{
    return Expense::factory()->create(array_merge([
        'expense_date' => now()->subDays(5)->format('Y-m-d'),
        'category' => 'laundry',
        'description' => 'Monthly laundry service',
        'amount' => 1200,
        'recorded_by' => ($by ?? User::factory()->frontDesk()->create())->id,
    ], $overrides));
}

function editError($component, string $field): ?string
{
    return $component->instance()->getErrorBag()->first($field) ?: null;
}

test('guests are sent to login', function () {
    $expense = editableExpense();

    $this->get(route('expenses.edit', $expense))->assertRedirect('/login');
});

test('front desk cannot open or use the edit form', function () {
    $desk = User::factory()->frontDesk()->create();
    $expense = editableExpense([], $desk);

    $this->actingAs($desk)->get(route('expenses.edit', $expense))->assertForbidden();
    Livewire::actingAs($desk)->test(EditExpense::class, ['expense' => $expense])->assertForbidden();
});

test('the form loads the current information', function () {
    $admin = User::factory()->admin()->create();
    $spent = now()->subDays(5)->format('Y-m-d');
    $expense = editableExpense(['amount' => '1200.5']);

    Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense])
        ->assertSet('expense_date', $spent)
        ->assertSet('category', 'laundry')
        ->assertSet('description', 'Monthly laundry service')
        ->assertSet('amount', '1200.50')
        ->assertSet('payment_status', 'unpaid')
        ->assertSet('payment_date', '');
});

test('the edit page shows the fixed fields as read only', function () {
    $admin = User::factory()->admin()->create();
    $recorder = User::factory()->frontDesk()->create(['name' => 'Maria Santos']);
    $expense = editableExpense([], $recorder);

    $this->actingAs($admin)->get('/expenses/EXP-0001/edit')
        ->assertOk()
        ->assertSee('Expense ID')
        ->assertSee('EXP-0001')
        ->assertSee('Recorded by')
        ->assertSee('Maria Santos')
        ->assertSee('Date created')
        ->assertSee($expense->created_at->format('M j, Y'))
        ->assertSee('cannot be changed')
        ->assertSee('Save changes');

    foreach (['expense_id', 'recorded_by', 'created_at', 'updated_at'] as $property) {
        expect(property_exists(EditExpense::class, $property))->toBeFalse();
    }
});

test('admin can update the date, category, description and amount', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();
    $newDate = now()->subDays(2)->format('Y-m-d');

    changeExpense($admin, $expense, [
        'expense_date' => $newDate,
        'category' => 'utilities',
        'description' => 'Electricity bill',
        'amount' => '₱6,500.75',
    ])->assertHasNoErrors()->assertRedirect(route('expenses.show', $expense));

    $fresh = $expense->fresh();

    expect($fresh->expense_date->format('Y-m-d'))->toBe($newDate)
        ->and($fresh->category)->toBe(ExpenseCategory::Utilities)
        ->and($fresh->description)->toBe('Electricity bill')
        ->and($fresh->amount)->toBe('6500.75')
        ->and(session('status'))->toBe('EXP-0001 was updated.');
});

test('editing changes the same record and never creates a duplicate', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();
    $other = editableExpense(['description' => 'Another expense']);

    changeExpense($admin, $expense, ['description' => 'Corrected description', 'amount' => '999']);
    changeExpense($admin, $expense, ['description' => 'Corrected again']);

    expect(Expense::count())->toBe(2)
        ->and($expense->fresh()->expense_id)->toBe('EXP-0001')
        ->and($other->fresh()->description)->toBe('Another expense')
        ->and($other->fresh()->amount)->toBe('1200.00');
});

test('the original recorder stays when another user edits', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = editableExpense(['created_at' => now()->subDays(3)], $desk);
    $before = $expense->fresh();

    $this->travel(5)->minutes();

    changeExpense($admin, $expense, ['description' => 'Corrected by the owner'])->assertHasNoErrors();

    $after = $expense->fresh();

    expect($after->description)->toBe('Corrected by the owner')
        ->and($after->recorded_by)->toBe($desk->id)
        ->and($after->recorder->is($desk))->toBeTrue()
        ->and($after->expense_id)->toBe('EXP-0001')
        ->and($after->created_at->equalTo($before->created_at))->toBeTrue()
        ->and($after->updated_at->greaterThan($before->updated_at))->toBeTrue();
});

test('input is trimmed and cleaned', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    changeExpense($admin, $expense, ['description' => "   Hot \t  water\n heater\x07  "])->assertHasNoErrors();

    expect($expense->fresh()->description)->toBe('Hot water heater');
});

test('saving without changes says so', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    changeExpense($admin, $expense)->assertHasNoErrors();

    expect(session('status'))->toBe('No changes were made to EXP-0001.');
});

test('the date category description and amount rules still apply when editing', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    foreach (['', 'not a date', '2026-02-31', '1999-12-31', now()->addDay()->format('Y-m-d')] as $bad) {
        changeExpense($admin, $expense, ['expense_date' => $bad])->assertHasErrors(['expense_date']);
    }

    changeExpense($admin, $expense, ['category' => ''])->assertHasErrors(['category' => 'required']);
    changeExpense($admin, $expense, ['category' => 'nonsense'])->assertHasErrors(['category']);

    changeExpense($admin, $expense, ['description' => '  '])->assertHasErrors(['description' => 'required']);
    changeExpense($admin, $expense, ['description' => 'ab'])->assertHasErrors(['description' => 'min']);
    changeExpense($admin, $expense, ['description' => str_repeat('a', 256)])->assertHasErrors(['description' => 'max']);

    foreach (['0', '0.00', '-5', '₱-100'] as $bad) {
        $component = changeExpense($admin, $expense, ['amount' => $bad])->assertHasErrors(['amount']);

        expect(editError($component, 'amount'))->toBe('The amount must be greater than zero.');
    }

    foreach (['', 'abc', '10.999', '100000000', '1e3'] as $bad) {
        changeExpense($admin, $expense, ['amount' => $bad])->assertHasErrors(['amount']);
    }

    $fresh = $expense->fresh();

    expect($fresh->description)->toBe('Monthly laundry service')
        ->and($fresh->amount)->toBe('1200.00')
        ->and($fresh->category)->toBe(ExpenseCategory::Laundry);
});

test('an unpaid expense can be marked as paid with a payment date', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();
    $paidOn = now()->subDays(1)->format('Y-m-d');

    changeExpense($admin, $expense, ['payment_status' => 'paid', 'payment_date' => $paidOn])
        ->assertHasNoErrors()
        ->assertRedirect(route('expenses.show', $expense));

    $fresh = $expense->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date->format('Y-m-d'))->toBe($paidOn)
        ->and(session('status'))->toBe('EXP-0001 was updated and marked as paid.');
});

test('marking as paid offers today as the payment date', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense])
        ->assertSet('payment_date', '')
        ->set('payment_status', 'paid')
        ->assertSet('payment_date', now()->format('Y-m-d'));
});

test('marking as paid needs a valid payment date', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    changeExpense($admin, $expense, ['payment_status' => 'paid', 'payment_date' => ''])
        ->assertHasErrors(['payment_date' => 'required']);

    $before = changeExpense($admin, $expense, [
        'payment_status' => 'paid',
        'payment_date' => now()->subDays(9)->format('Y-m-d'),
    ])->assertHasErrors(['payment_date']);

    expect(editError($before, 'payment_date'))->toBe('The payment date cannot be before the expense date.');

    $future = changeExpense($admin, $expense, [
        'payment_status' => 'paid',
        'payment_date' => now()->addDay()->format('Y-m-d'),
    ])->assertHasErrors(['payment_date']);

    expect(editError($future, 'payment_date'))->toBe('The payment date cannot be in the future.');

    expect($expense->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('an unpaid expense ignores any payment date that was typed', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    changeExpense($admin, $expense, ['payment_status' => 'unpaid', 'payment_date' => 'garbage'])->assertHasNoErrors();

    expect($expense->fresh()->payment_date)->toBeNull();
});

test('a paid expense stays paid even if the form tries to set it back', function () {
    $admin = User::factory()->admin()->create();
    $paidOn = now()->subDay()->format('Y-m-d');
    $expense = editableExpense(['payment_status' => 'paid', 'payment_date' => $paidOn]);

    changeExpense($admin, $expense, ['payment_status' => 'unpaid', 'description' => 'Fixed typo'])
        ->assertHasNoErrors();

    $fresh = $expense->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date->format('Y-m-d'))->toBe($paidOn)
        ->and($fresh->description)->toBe('Fixed typo');
});

test('a paid expense cannot lose its payment date', function () {
    $admin = User::factory()->admin()->create();
    $paidOn = now()->subDay()->format('Y-m-d');
    $expense = editableExpense(['payment_status' => 'paid', 'payment_date' => $paidOn]);

    changeExpense($admin, $expense, ['payment_status' => 'unpaid', 'payment_date' => '', 'description' => 'Should not save'])
        ->assertHasErrors(['payment_date' => 'required']);

    $fresh = $expense->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date->format('Y-m-d'))->toBe($paidOn)
        ->and($fresh->description)->toBe('Monthly laundry service');
});

test('the details and payment date of a paid expense can be corrected', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense(['payment_status' => 'paid', 'payment_date' => now()->subDay()->format('Y-m-d')]);
    $newPayment = now()->subDays(2)->format('Y-m-d');

    changeExpense($admin, $expense, ['amount' => '1250.75', 'category' => 'supplies', 'payment_date' => $newPayment])
        ->assertHasNoErrors();

    $fresh = $expense->fresh();

    expect($fresh->amount)->toBe('1250.75')
        ->and($fresh->category)->toBe(ExpenseCategory::Supplies)
        ->and($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->payment_date->format('Y-m-d'))->toBe($newPayment)
        ->and(session('status'))->toBe('EXP-0001 was updated.');
});

test('the dates of a paid expense must stay consistent', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense([
        'expense_date' => now()->subDays(5)->format('Y-m-d'),
        'payment_status' => 'paid',
        'payment_date' => now()->subDays(3)->format('Y-m-d'),
    ]);

    // Moving the expense date after its payment date is refused.
    changeExpense($admin, $expense, ['expense_date' => now()->subDays(1)->format('Y-m-d')])
        ->assertHasErrors(['payment_date']);

    // A payment date without a value is refused too.
    changeExpense($admin, $expense, ['payment_date' => ''])->assertHasErrors(['payment_date' => 'required']);

    expect($expense->fresh()->expense_date->format('Y-m-d'))->toBe(now()->subDays(5)->format('Y-m-d'));
});

test('an edit based on an out of date form is refused', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    $component = Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense]);

    DB::table('expenses')->where('id', $expense->id)->update([
        'description' => 'Changed elsewhere',
        'updated_at' => now()->addMinutes(5),
    ]);

    $component->set('description', 'My late change')
        ->call('save')
        ->assertSee('This expense was changed by someone else while you were editing.');

    expect($expense->fresh()->description)->toBe('Changed elsewhere');
});

test('an expense deleted while editing sends you back to the list', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    $component = Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense]);

    Expense::find($expense->id)->deleteUnpaid();

    $component->set('description', 'Too late')->call('save')->assertRedirect(route('expenses.index'));

    expect(session('status'))->toBe('That expense no longer exists.');
});

test('admin can delete an unpaid expense and it is only hidden', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense])
        ->call('delete')
        ->assertRedirect(route('expenses.index'));

    $trashed = Expense::withTrashed()->find($expense->id);

    expect(Expense::count())->toBe(0)
        ->and($trashed->deleted_at)->not->toBeNull()
        ->and($trashed->deleted_by)->toBe($admin->id)
        ->and(session('status'))->toBe('Expense EXP-0001 was deleted.');

    $this->actingAs($admin)->get('/expenses')->assertDontSee('Monthly laundry service');
    $this->actingAs($admin)->get('/expenses/EXP-0001/edit')->assertNotFound();
});

test('a paid expense cannot be deleted', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense(['payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense])
        ->call('delete')
        ->assertSee('A paid expense cannot be deleted.');

    expect(Expense::count())->toBe(1)
        ->and($expense->fresh()->deleted_by)->toBeNull();
});

test('an expense paid in another tab cannot be deleted from a stale form', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    $component = Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense]);

    Expense::find($expense->id)->update(['payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    $component->call('delete')->assertSee('A paid expense cannot be deleted.');

    expect(Expense::count())->toBe(1);
});

test('the edit then delete route to removing a paid expense is closed', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense(['payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    $component = changeExpense($admin, $expense, ['payment_status' => 'unpaid', 'payment_date' => '']);

    expect($expense->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense->fresh()])->call('delete');

    expect(Expense::count())->toBe(1);
});

test('the delete button shows for unpaid expenses and a note for paid ones', function () {
    $admin = User::factory()->admin()->create();
    editableExpense();
    editableExpense(['description' => 'Paid one', 'payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    $this->actingAs($admin)->get('/expenses/EXP-0001/edit')
        ->assertSee('Delete expense')
        ->assertSee('Delete EXP-0001 (Monthly laundry service, ₱1,200.00)?');

    $this->actingAs($admin)->get('/expenses/EXP-0002/edit')
        ->assertSee('so it cannot be deleted')
        ->assertDontSee('wire:click="delete"', false);
});

test('front desk cannot delete expenses', function () {
    $desk = User::factory()->frontDesk()->create();
    $expense = editableExpense([], $desk);

    Livewire::actingAs($desk)->test(EditExpense::class, ['expense' => $expense])->assertForbidden();

    expect(Expense::count())->toBe(1);
});

test('the changes show on the list and the details page', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    changeExpense($admin, $expense, ['description' => 'Deep clean', 'category' => 'repairs_maintenance', 'amount' => '4500']);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('Deep clean')
        ->assertSee('Repairs & Maintenance')
        ->assertSee('₱4,500.00')
        ->assertDontSee('Monthly laundry service');

    $this->actingAs($admin)->get('/expenses/EXP-0001')
        ->assertSee('Deep clean')
        ->assertDontSee('Monthly laundry service');
});

test('the details page shows the confirmation message', function () {
    $admin = User::factory()->admin()->create();
    editableExpense();

    $this->actingAs($admin)
        ->withSession(['status' => 'EXP-0001 was updated.'])
        ->get('/expenses/EXP-0001')
        ->assertSee('EXP-0001 was updated.');
});

test('html in a description is escaped on the edit page', function () {
    $admin = User::factory()->admin()->create();
    editableExpense(['description' => '<script>alert(1)</script>']);

    $this->actingAs($admin)->get('/expenses/EXP-0001/edit')
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false);
});

test('unknown or malformed expense ids give a 404', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/expenses/EXP-9999/edit')->assertNotFound();
    $this->actingAs($admin)->get('/expenses/abc/edit')->assertNotFound();
});

test('using a form for an expense deleted elsewhere sends you back instead of crashing', function () {
    $admin = User::factory()->admin()->create();
    $expense = editableExpense();

    $component = Livewire::actingAs($admin)->test(EditExpense::class, ['expense' => $expense]);

    Expense::find($expense->id)->deleteUnpaid();

    $component->set('payment_status', 'paid')->assertRedirect(route('expenses.index'));

    expect(session('status'))->toBe('That expense no longer exists.');
});