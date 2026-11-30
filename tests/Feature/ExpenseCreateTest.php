<?php

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Livewire\Expenses\Create as CreateExpense;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function recordExpense(User $user, array $values = [])
{
    $values = array_merge([
        'expense_date' => now()->format('Y-m-d'),
        'category' => 'laundry',
        'description' => 'Monthly laundry service',
        'amount' => '1200',
        'payment_status' => 'paid',
        'payment_date' => now()->format('Y-m-d'),
    ], $values);

    $component = Livewire::actingAs($user)->test(CreateExpense::class);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

function expenseError($component, string $field): ?string
{
    return $component->instance()->getErrorBag()->first($field) ?: null;
}

test('guests are sent to login', function () {
    $this->get('/expenses/create')->assertRedirect('/login');
    $this->get('/expenses')->assertRedirect('/login');
});

test('both admin and front desk can open the form and see every category', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $page = $this->actingAs($user)->get('/expenses/create')
            ->assertOk()
            ->assertSee('Save expense')
            ->assertSee('Expense date')
            ->assertSee('Description')
            ->assertSee('Amount (₱)')
            ->assertSee('Payment status');

        foreach (ExpenseCategory::cases() as $category) {
            $page->assertSee($category->label());
        }
    }
});

test('the form starts with today, paid, and no category chosen', function () {
    $user = User::factory()->frontDesk()->create();
    $today = now()->format('Y-m-d');

    Livewire::actingAs($user)->test(CreateExpense::class)
        ->assertSet('expense_date', $today)
        ->assertSet('payment_status', 'paid')
        ->assertSet('payment_date', $today)
        ->assertSet('category', '')
        ->assertSet('description', '')
        ->assertSet('amount', '');
});

test('the front desk can record an expense', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user)->assertHasNoErrors()->assertRedirect(route('expenses.index'));

    expect(Expense::count())->toBe(1);
});

test('an expense is saved with every field, a generated id and the user who recorded it', function () {
    $user = User::factory()->frontDesk()->create();
    $spent = now()->subDays(3)->format('Y-m-d');

    recordExpense($user, [
        'expense_date' => $spent,
        'category' => 'utilities',
        'description' => 'Electricity bill',
        'amount' => '6500.75',
        'payment_date' => now()->format('Y-m-d'),
    ])->assertHasNoErrors();

    $expense = Expense::first();

    expect($expense->expense_id)->toBe('EXP-0001')
        ->and($expense->expense_date->format('Y-m-d'))->toBe($spent)
        ->and($expense->category)->toBe(ExpenseCategory::Utilities)
        ->and($expense->description)->toBe('Electricity bill')
        ->and($expense->amount)->toBe('6500.75')
        ->and($expense->payment_status)->toBe(PaymentStatus::Paid)
        ->and($expense->payment_date->format('Y-m-d'))->toBe(now()->format('Y-m-d'))
        ->and($expense->recorded_by)->toBe($user->id)
        ->and($expense->recorder->is($user))->toBeTrue()
        ->and(session('status'))->toContain('EXP-0001')->toContain('Utilities')->toContain('₱6,500.75');
});

test('expense ids are generated one after another', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user);
    recordExpense($user, ['description' => 'Second expense']);

    expect(Expense::orderBy('id')->pluck('expense_id')->all())->toBe(['EXP-0001', 'EXP-0002']);
});

test('the id and the user cannot be sent from the form', function () {
    expect(property_exists(CreateExpense::class, 'expense_id'))->toBeFalse()
        ->and(property_exists(CreateExpense::class, 'recorded_by'))->toBeFalse();
});

test('an unpaid expense is saved with no payment date, even if one was typed', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['payment_status' => 'unpaid', 'payment_date' => 'garbage'])->assertHasNoErrors();

    $expense = Expense::first();

    expect($expense->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($expense->payment_date)->toBeNull();
});

test('the payment date only shows while the status is paid', function () {
    $user = User::factory()->frontDesk()->create();

    Livewire::actingAs($user)->test(CreateExpense::class)
        ->assertSee('Payment date')
        ->set('payment_status', 'unpaid')
        ->assertDontSee('Payment date')
        ->set('payment_status', 'paid')
        ->assertSee('Payment date');
});

test('a paid expense needs a payment date', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['payment_date' => ''])->assertHasErrors(['payment_date' => 'required']);

    expect(Expense::count())->toBe(0);
});

test('the payment date cannot be before the expense date or in the future', function () {
    $user = User::factory()->frontDesk()->create();

    $before = recordExpense($user, [
        'expense_date' => now()->subDays(2)->format('Y-m-d'),
        'payment_date' => now()->subDays(5)->format('Y-m-d'),
    ])->assertHasErrors(['payment_date']);

    expect(expenseError($before, 'payment_date'))->toBe('The payment date cannot be before the expense date.');

    $future = recordExpense($user, ['payment_date' => now()->addDay()->format('Y-m-d')])
        ->assertHasErrors(['payment_date']);

    expect(expenseError($future, 'payment_date'))->toBe('The payment date cannot be in the future.');

    expect(Expense::count())->toBe(0);
});

test('the expense date must be a real date that is not in the future', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['', 'not a date', '2026-02-31', '1999-12-31', now()->addDay()->format('Y-m-d')] as $bad) {
        recordExpense($user, ['expense_date' => $bad, 'payment_date' => now()->format('Y-m-d')])
            ->assertHasErrors(['expense_date']);
    }

    expect(Expense::count())->toBe(0);

    recordExpense($user, ['expense_date' => '2000-01-01', 'payment_date' => now()->format('Y-m-d')])->assertHasNoErrors();

    expect(Expense::count())->toBe(1);
});

test('the category is required and must be one of the listed categories', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['category' => ''])->assertHasErrors(['category' => 'required']);
    recordExpense($user, ['category' => 'nonsense'])->assertHasErrors(['category']);
    recordExpense($user, ['category' => 'LAUNDRY'])->assertHasErrors(['category']);

    expect(Expense::count())->toBe(0);

    foreach (ExpenseCategory::cases() as $category) {
        recordExpense($user, ['category' => $category->value])->assertHasNoErrors();
    }

    expect(Expense::count())->toBe(count(ExpenseCategory::cases()));
});

test('the description is required and length limited', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['description' => '   '])->assertHasErrors(['description' => 'required']);
    recordExpense($user, ['description' => 'ab'])->assertHasErrors(['description' => 'min']);
    recordExpense($user, ['description' => str_repeat('a', 256)])->assertHasErrors(['description' => 'max']);

    expect(Expense::count())->toBe(0);

    recordExpense($user, ['description' => str_repeat('a', 255)])->assertHasNoErrors();
    recordExpense($user, ['description' => 'abc'])->assertHasNoErrors();

    expect(Expense::count())->toBe(2);
});

test('the description is cleaned of extra spaces and control characters', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['description' => "   Monthly \t  laundry\n\n service\x07  "])->assertHasNoErrors();

    expect(Expense::first()->description)->toBe('Monthly laundry service');
});

test('the amount must be greater than zero', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['0', '0.00', '-5', '-0.01', '₱-100'] as $bad) {
        $component = recordExpense($user, ['amount' => $bad])->assertHasErrors(['amount']);

        expect(expenseError($component, 'amount'))->toBe('The amount must be greater than zero.');
    }

    expect(Expense::count())->toBe(0);
});

test('the amount must be a valid number with at most two decimals that fits', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['', 'abc', '10.999', '100000000', '1e3', '1.2.3', '5.'] as $bad) {
        recordExpense($user, ['amount' => $bad])->assertHasErrors(['amount']);
    }

    expect(Expense::count())->toBe(0);
});

test('the amount accepts pesos, commas and decimals and stores two decimal places', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['₱1,200.50', '0.01', '99999999.99', '850'] as $good) {
        recordExpense($user, ['amount' => $good])->assertHasNoErrors();
    }

    expect(Expense::orderBy('id')->pluck('amount')->all())->toBe(['1200.50', '0.01', '99999999.99', '850.00']);
});

test('the payment status must be valid', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['payment_status' => 'refunded'])->assertHasErrors(['payment_status']);
    recordExpense($user, ['payment_status' => ''])->assertHasErrors(['payment_status']);

    expect(Expense::count())->toBe(0);
});

test('a failed form saves nothing', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['category' => '', 'description' => '', 'amount' => '0'])->assertHasErrors();

    expect(Expense::count())->toBe(0);
});

test('admin can record an expense too', function () {
    $admin = User::factory()->admin()->create();

    recordExpense($admin)->assertHasNoErrors();

    expect(Expense::first()->recorded_by)->toBe($admin->id);
});

test('the expenses page shows the success message after saving', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)
        ->withSession(['status' => 'Expense EXP-0001 (Laundry, ₱1,200.00) was recorded.'])
        ->get('/expenses')
        ->assertSee('Expense EXP-0001 (Laundry, ₱1,200.00) was recorded.');
});

test('the expenses page shows an empty state when there are none', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/expenses')
        ->assertOk()
        ->assertSee('No expenses yet')
        ->assertSee(route('expenses.create'), false);
});

test('the admin sees every expense and front desk sees only their own', function () {
    $deskA = User::factory()->frontDesk()->create();
    $deskB = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();

    Expense::factory()->create(['description' => 'Recorded by desk A', 'recorded_by' => $deskA->id]);
    Expense::factory()->create(['description' => 'Recorded by desk B', 'recorded_by' => $deskB->id]);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('Recorded by desk A')
        ->assertSee('Recorded by desk B')
        ->assertSee('Recorded By');

    $this->actingAs($deskA)->get('/expenses')
        ->assertSee('Recorded by desk A')
        ->assertDontSee('Recorded by desk B');

    $this->actingAs($deskB)->get('/expenses')
        ->assertSee('Recorded by desk B')
        ->assertDontSee('Recorded by desk A');
});

test('the expenses page shows the saved details and escapes html', function () {
    $user = User::factory()->frontDesk()->create();

    recordExpense($user, ['description' => '<script>alert(1)</script>', 'amount' => '1234.5'])->assertHasNoErrors();

    $this->actingAs($user)->get('/expenses')
        ->assertOk()
        ->assertSee('EXP-0001')
        ->assertSee('Laundry')
        ->assertSee('₱1,234.50')
        ->assertSee('Paid')
        ->assertDontSee('<script>alert(1)</script>', false);
});

test('a deleted expense does not show on the expenses page', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $expense = Expense::factory()->create(['description' => 'Mistaken entry']);

    $expense->deleteUnpaid();

    $this->get('/expenses')->assertDontSee('Mistaken entry')->assertSee('No expenses yet');
});