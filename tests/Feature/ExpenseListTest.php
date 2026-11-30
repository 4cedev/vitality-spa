<?php

use App\Livewire\Expenses\Index as ExpenseList;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function listedExpense(array $attributes = [], ?User $by = null): Expense
{
    return Expense::factory()->create(array_merge([
        'recorded_by' => ($by ?? User::factory()->frontDesk()->create())->id,
    ], $attributes));
}

function expenseDay(int $daysAgo): string
{
    return now()->subDays($daysAgo)->format('Y-m-d');
}

test('guests are sent to login', function () {
    $expense = listedExpense();

    $this->get('/expenses')->assertRedirect('/login');
    $this->get(route('expenses.show', $expense))->assertRedirect('/login');
    Livewire::test(ExpenseList::class)->assertForbidden();
});

test('both admin and front desk can open the expenses page', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/expenses')
            ->assertOk()
            ->assertSee('Add expense');
    }
});

test('the sidebar link to expenses is active', function () {
    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')
        ->assertSee(route('expenses.index'), false);
});

test('the table shows every required column and value', function () {
    $admin = User::factory()->admin()->create();
    $recorder = User::factory()->frontDesk()->create(['name' => 'Maria Santos']);
    $spent = now()->subDays(8);
    $created = now()->subDays(2)->setTime(14, 30);

    listedExpense([
        'expense_date' => $spent->format('Y-m-d'),
        'category' => 'utilities',
        'description' => 'Electricity bill',
        'amount' => 6500.75,
        'created_at' => $created,
    ], $recorder);

    $this->actingAs($admin)->get('/expenses')
        ->assertOk()
        ->assertSee('Expense ID')
        ->assertSee('Expense Date')
        ->assertSee('Category')
        ->assertSee('Description')
        ->assertSee('Amount')
        ->assertSee('Recorded By')
        ->assertSee('Date Created')
        ->assertSee('EXP-0001')
        ->assertSee($spent->format('M j, Y'))
        ->assertSee('Utilities')
        ->assertSee('Electricity bill')
        ->assertSee('₱6,500.75')
        ->assertSee('Maria Santos')
        ->assertSee($created->format('M j, Y'))
        ->assertSee('2:30 PM')
        ->assertSee('View')
        ->assertSee('Edit');
});

test('money is formatted with the peso sign, thousands separators and two decimals', function () {
    $admin = User::factory()->admin()->create();
    listedExpense(['amount' => 1500]);
    listedExpense(['amount' => '0.50']);
    listedExpense(['amount' => '1234567.8']);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('₱1,500.00')
        ->assertSee('₱0.50')
        ->assertSee('₱1,234,567.80');
});

test('payment status and date are shown', function () {
    $admin = User::factory()->admin()->create();
    listedExpense(['description' => 'Paid one', 'expense_date' => expenseDay(3), 'payment_status' => 'paid', 'payment_date' => expenseDay(1)]);
    listedExpense(['description' => 'Unpaid one']);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('Paid')
        ->assertSee('Unpaid')
        ->assertSee(now()->subDays(1)->format('M j, Y'));
});

test('the most recent expenses come first', function () {
    $admin = User::factory()->admin()->create();
    listedExpense(['description' => 'Older expense', 'expense_date' => expenseDay(10)]);
    listedExpense(['description' => 'Newest expense', 'expense_date' => expenseDay(0)]);
    listedExpense(['description' => 'Middle expense', 'expense_date' => expenseDay(5)]);

    $this->actingAs($admin)->get('/expenses')
        ->assertSeeInOrder(['Newest expense', 'Middle expense', 'Older expense']);
});

test('expenses on the same date show the one entered later first', function () {
    $admin = User::factory()->admin()->create();
    listedExpense(['description' => 'Entered first', 'expense_date' => expenseDay(2)]);
    listedExpense(['description' => 'Entered second', 'expense_date' => expenseDay(2)]);

    $this->actingAs($admin)->get('/expenses')->assertSeeInOrder(['Entered second', 'Entered first']);
});

test('an old expense entered late does not jump above more recent spending', function () {
    $admin = User::factory()->admin()->create();
    listedExpense(['description' => 'Spent today', 'expense_date' => expenseDay(0)]);
    listedExpense(['description' => 'Spent last month but entered later', 'expense_date' => expenseDay(25)]);

    $this->actingAs($admin)->get('/expenses')
        ->assertSeeInOrder(['Spent today', 'Spent last month but entered later']);
});

test('the list is paginated fifteen per page', function () {
    $admin = User::factory()->admin()->create();

    foreach (range(1, 16) as $daysAgo) {
        listedExpense(['expense_date' => expenseDay($daysAgo)]);
    }

    Livewire::actingAs($admin)->test(ExpenseList::class)
        ->assertSee('EXP-0001')
        ->assertSee('EXP-0015')
        ->assertDontSee('EXP-0016')
        ->assertSee('16 expenses recorded');
});

test('an empty state shows when there are no expenses', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/expenses')
        ->assertOk()
        ->assertSee('No expenses yet')
        ->assertSee(route('expenses.create'), false)
        ->assertSee('0 expenses recorded');
});

test('the header counts the expenses', function () {
    $admin = User::factory()->admin()->create();
    listedExpense();

    $this->actingAs($admin)->get('/expenses')->assertSee('1 expense recorded');

    listedExpense();

    $this->actingAs($admin)->get('/expenses')->assertSee('2 expenses recorded');
});

test('the admin sees every expense and front desk sees only their own', function () {
    $deskA = User::factory()->frontDesk()->create();
    $deskB = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    listedExpense(['description' => 'Spent by desk A'], $deskA);
    listedExpense(['description' => 'Spent by desk B'], $deskB);
    listedExpense(['description' => 'Spent by the owner'], $admin);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('Spent by desk A')->assertSee('Spent by desk B')->assertSee('Spent by the owner')
        ->assertSee('3 expenses recorded');

    $this->actingAs($deskA)->get('/expenses')
        ->assertSee('Spent by desk A')->assertDontSee('Spent by desk B')->assertDontSee('Spent by the owner')
        ->assertSee('1 expense recorded by you');

    $this->actingAs($deskB)->get('/expenses')
        ->assertSee('Spent by desk B')->assertDontSee('Spent by desk A');
});

test('the view link is for everyone and the edit link is for the admin only', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = listedExpense([], $desk);

    $this->actingAs($admin)->get('/expenses')
        ->assertSee(route('expenses.show', $expense), false)
        ->assertSee(route('expenses.edit', $expense), false);

    $this->actingAs($desk)->get('/expenses')
        ->assertSee(route('expenses.show', $expense), false)
        ->assertDontSee(route('expenses.edit', $expense), false);
});

test('the success message shows on the list', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)
        ->withSession(['status' => 'Expense EXP-0001 (Laundry, ₱1,200.00) was recorded.'])
        ->get('/expenses')
        ->assertSee('Expense EXP-0001 (Laundry, ₱1,200.00) was recorded.');
});

test('a deleted expense is not listed and its page is gone', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $expense = listedExpense(['description' => 'Mistaken entry']);

    $expense->deleteUnpaid();

    $this->get('/expenses')->assertDontSee('Mistaken entry')->assertSee('No expenses yet');
    $this->get('/expenses/EXP-0001')->assertNotFound();
});

test('html in expense descriptions is escaped', function () {
    $admin = User::factory()->admin()->create();
    $expense = listedExpense(['description' => '<script>alert(1)</script>']);

    $this->actingAs($admin)->get('/expenses')->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($admin)->get(route('expenses.show', $expense))->assertDontSee('<script>alert(1)</script>', false);
});

test('the page runs the same number of queries however many expenses are listed', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/expenses')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    Expense::factory()->count(3)->create();
    $small = $countQueries();

    Expense::factory()->count(12)->create();
    $large = $countQueries();

    expect($large)->toBe($small);
});

test('the admin can open any expense and front desk only their own', function () {
    $deskA = User::factory()->frontDesk()->create();
    $deskB = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $mine = listedExpense(['description' => 'Mine'], $deskA);
    $theirs = listedExpense(['description' => 'Theirs'], $deskB);

    $this->actingAs($admin)->get(route('expenses.show', $mine))->assertOk()->assertSee('Mine');
    $this->actingAs($admin)->get(route('expenses.show', $theirs))->assertOk()->assertSee('Theirs');

    $this->actingAs($deskA)->get(route('expenses.show', $mine))->assertOk()->assertSee('Mine');
    $this->actingAs($deskA)->get(route('expenses.show', $theirs))->assertForbidden();
});

test('the details page shows the complete expense', function () {
    $admin = User::factory()->admin()->create();
    $recorder = User::factory()->frontDesk()->create(['name' => 'Maria Santos']);
    $expense = listedExpense([
        'expense_date' => expenseDay(3),
        'category' => 'utilities',
        'description' => 'Electricity bill',
        'amount' => 6500.75,
        'payment_status' => 'paid',
        'payment_date' => expenseDay(1),
    ], $recorder);

    $this->actingAs($admin)->get(route('expenses.show', $expense))
        ->assertOk()
        ->assertSee('EXP-0001')
        ->assertSee('Electricity bill')
        ->assertSee('Utilities')
        ->assertSee('₱6,500.75')
        ->assertSee(now()->subDays(3)->format('F j, Y'))
        ->assertSee(now()->subDays(1)->format('F j, Y'))
        ->assertSee('Paid')
        ->assertSee('Maria Santos')
        ->assertSee($expense->created_at->format('F j, Y'))
        ->assertSee('Back to Expenses');
});

test('an unpaid expense says it has not been paid yet', function () {
    $admin = User::factory()->admin()->create();
    $expense = listedExpense();

    $this->actingAs($admin)->get(route('expenses.show', $expense))
        ->assertSee('Unpaid')
        ->assertSee('Not paid yet');
});

test('the edit button on the details page is for admins only', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = listedExpense([], $desk);

    $this->actingAs($admin)->get(route('expenses.show', $expense))
        ->assertSee(route('expenses.edit', $expense), false);

    $this->actingAs($desk)->get(route('expenses.show', $expense))
        ->assertOk()
        ->assertDontSee(route('expenses.edit', $expense), false);
});

test('only the admin can open the edit page', function () {
    $desk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $expense = listedExpense(['description' => 'Electricity bill'], $desk);

    $this->get(route('expenses.edit', $expense))->assertRedirect('/login');
    $this->actingAs($desk)->get(route('expenses.edit', $expense))->assertForbidden();
    $this->actingAs($admin)->get(route('expenses.edit', $expense))->assertOk()->assertSee('EXP-0001');
});

test('unknown or malformed expense ids give a 404', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/expenses/EXP-9999')->assertNotFound();
    $this->actingAs($admin)->get('/expenses/abc')->assertNotFound();
    $this->actingAs($admin)->get('/expenses/EXP-9999/edit')->assertNotFound();
});