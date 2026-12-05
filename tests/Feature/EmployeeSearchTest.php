<?php

use App\Livewire\Expenses\Index as ExpenseFilterList;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function filterableExpense(array $attributes = [], ?User $by = null): Expense
{
    return Expense::factory()->create(array_merge([
        'recorded_by' => ($by ?? User::factory()->frontDesk()->create())->id,
    ], $attributes));
}

function expenseListAs(User $user)
{
    return Livewire::actingAs($user)->test(ExpenseFilterList::class);
}

test('guests cannot use the expense list', function () {
    $this->get('/expenses')->assertRedirect('/login');
    Livewire::test(ExpenseFilterList::class)->assertForbidden();
});

test('both admin and front desk can search and filter their expenses', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        filterableExpense(['description' => 'Needle expense'], $user);
        filterableExpense(['description' => 'Haystack expense'], $user);

        expenseListAs($user)->set('search', 'needle')
            ->assertSee('Needle expense')
            ->assertDontSee('Haystack expense');
    }
});

test('search finds expenses by expense id', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Alpha item']);    // EXP-0001
    filterableExpense(['description' => 'Bravo item']);    // EXP-0002
    filterableExpense(['description' => 'Charlie item']);  // EXP-0003

    expenseListAs($admin)->set('search', 'EXP-0002')->assertSee('Bravo item')->assertDontSee('Alpha item')->assertDontSee('Charlie item');
    expenseListAs($admin)->set('search', 'exp-0002')->assertSee('Bravo item')->assertDontSee('Alpha item');
    expenseListAs($admin)->set('search', '0002')->assertSee('Bravo item')->assertDontSee('Alpha item');
});

test('search finds expenses by part of the description, ignoring capitals and extra spaces', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Monthly laundry service']);
    filterableExpense(['description' => 'Electricity bill']);

    expenseListAs($admin)->set('search', 'laundry')->assertSee('Monthly laundry service')->assertDontSee('Electricity bill');
    expenseListAs($admin)->set('search', '  MONTHLY    Laundry ')->assertSee('Monthly laundry service')->assertDontSee('Electricity bill');
});

test('search finds an expense that would be on another page', function () {
    $admin = User::factory()->admin()->create();

    foreach (range(1, 16) as $daysAgo) {
        filterableExpense(['expense_date' => now()->subDays($daysAgo)->format('Y-m-d')]);
    }

    // EXP-0016 is the oldest, so it sits on the second page of the unfiltered list.
    expenseListAs($admin)->set('search', 'EXP-0016')->assertSee('EXP-0016')->assertDontSee('EXP-0001');
});

test('percent and underscore are searched literally', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Monthly laundry service']);

    expenseListAs($admin)->set('search', '%')->assertSee('No matching expenses');
    expenseListAs($admin)->set('search', '_')->assertSee('No matching expenses');
});

test('the category filter shows only that category', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry', 'description' => 'Laundry one']);
    filterableExpense(['category' => 'utilities', 'description' => 'Utilities one']);
    filterableExpense(['category' => 'supplies', 'description' => 'Supplies one']);

    expenseListAs($admin)->set('categoryFilter', 'laundry')
        ->assertSee('Laundry one')
        ->assertDontSee('Utilities one')
        ->assertDontSee('Supplies one');
});

test('the payment status filter shows only that status', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Unpaid bill']);
    filterableExpense(['description' => 'Settled bill', 'payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);

    expenseListAs($admin)->set('statusFilter', 'unpaid')->assertSee('Unpaid bill')->assertDontSee('Settled bill');
    expenseListAs($admin)->set('statusFilter', 'paid')->assertSee('Settled bill')->assertDontSee('Unpaid bill');
});

test('search category and status work together', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry', 'description' => 'Laundry of towels']);
    filterableExpense(['category' => 'laundry', 'description' => 'Laundry of robes', 'payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);
    filterableExpense(['category' => 'supplies', 'description' => 'Towels for sale']);

    expenseListAs($admin)->set('search', 'towels')->set('categoryFilter', 'laundry')->set('statusFilter', 'unpaid')
        ->assertSee('Laundry of towels')
        ->assertDontSee('Laundry of robes')
        ->assertDontSee('Towels for sale');
});

test('a single expense date can be viewed by using the same date twice', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Day before', 'expense_date' => '2026-01-09']);
    filterableExpense(['description' => 'Exact day', 'expense_date' => '2026-01-10']);
    filterableExpense(['description' => 'Day after', 'expense_date' => '2026-01-11']);

    expenseListAs($admin)->set('dateFrom', '2026-01-10')->set('dateTo', '2026-01-10')
        ->assertSee('Exact day')
        ->assertDontSee('Day before')
        ->assertDontSee('Day after');
});

test('a date range includes both end dates', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Before range', 'expense_date' => '2026-01-09']);
    filterableExpense(['description' => 'First day', 'expense_date' => '2026-01-10']);
    filterableExpense(['description' => 'Middle day', 'expense_date' => '2026-01-15']);
    filterableExpense(['description' => 'Last day', 'expense_date' => '2026-01-20']);
    filterableExpense(['description' => 'After range', 'expense_date' => '2026-01-21']);

    expenseListAs($admin)->set('dateFrom', '2026-01-10')->set('dateTo', '2026-01-20')
        ->assertSee('First day')->assertSee('Middle day')->assertSee('Last day')
        ->assertDontSee('Before range')->assertDontSee('After range');
});

test('the date filter works with only a from date or only a to date', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'Early expense', 'expense_date' => '2026-01-05']);
    filterableExpense(['description' => 'Late expense', 'expense_date' => '2026-01-25']);

    expenseListAs($admin)->set('dateFrom', '2026-01-10')->assertSee('Late expense')->assertDontSee('Early expense');
    expenseListAs($admin)->set('dateTo', '2026-01-10')->assertSee('Early expense')->assertDontSee('Late expense');
});

test('laundry expenses within a particular month can be found and totalled', function () {
    $this->travelTo(Carbon::parse('2026-11-30 12:00:00'));
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry', 'expense_date' => '2026-10-31', 'amount' => 500, 'description' => 'October laundry']);
    filterableExpense(['category' => 'laundry', 'expense_date' => '2026-11-01', 'amount' => 1200, 'description' => 'Start of November laundry']);
    filterableExpense(['category' => 'laundry', 'expense_date' => '2026-11-30', 'amount' => 800.5, 'description' => 'End of November laundry']);
    filterableExpense(['category' => 'utilities', 'expense_date' => '2026-11-15', 'amount' => 6500, 'description' => 'November electricity']);

    expenseListAs($admin)->set('categoryFilter', 'laundry')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('Start of November laundry')
        ->assertSee('End of November laundry')
        ->assertDontSee('October laundry')
        ->assertDontSee('November electricity')
        ->assertSee('Total of matching expenses')
        ->assertSee('₱2,000.50')
        ->assertSee('Showing 2 of 4 expenses');
});

test('the quick buttons fill in the dates', function () {
    $this->travelTo(Carbon::parse('2026-11-18 12:00:00'));
    $admin = User::factory()->admin()->create();
    filterableExpense();

    expenseListAs($admin)->call('quickRange', 'today')
        ->assertSet('dateFrom', '2026-11-18')->assertSet('dateTo', '2026-11-18');

    expenseListAs($admin)->call('quickRange', 'this_month')
        ->assertSet('dateFrom', '2026-11-01')->assertSet('dateTo', '2026-11-30');

    expenseListAs($admin)->call('quickRange', 'last_month')
        ->assertSet('dateFrom', '2026-10-01')->assertSet('dateTo', '2026-10-31');

    expenseListAs($admin)->call('quickRange', 'nonsense')
        ->assertSet('dateFrom', '')->assertSet('dateTo', '');
});

test('last month works across a year boundary and at the end of a long month', function () {
    $this->travelTo(Carbon::parse('2027-01-31 12:00:00'));
    $admin = User::factory()->admin()->create();
    filterableExpense();

    expenseListAs($admin)->call('quickRange', 'last_month')
        ->assertSet('dateFrom', '2026-12-01')->assertSet('dateTo', '2026-12-31');

    $this->travelTo(Carbon::parse('2027-03-31 12:00:00'));

    expenseListAs($admin)->call('quickRange', 'last_month')
        ->assertSet('dateFrom', '2027-02-01')->assertSet('dateTo', '2027-02-28');
});

test('impossible dates are ignored', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'A normal expense']);

    expenseListAs($admin)->set('dateFrom', '2026-02-31')->set('dateTo', 'not a date')
        ->assertSee('A normal expense')
        ->assertSee('1 expense recorded')
        ->assertDontSee('Showing 1 of 1');
});

test('a from date later than the to date explains why nothing matches', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['expense_date' => '2026-01-15']);

    expenseListAs($admin)->set('dateFrom', '2026-01-20')->set('dateTo', '2026-01-10')
        ->assertSee('The From date is later than the To date')
        ->assertSee('No matching expenses');
});

test('unknown category and status values are ignored', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'First expense']);
    filterableExpense(['description' => 'Second expense']);

    expenseListAs($admin)->set('categoryFilter', 'nonsense')->set('statusFilter', "paid' OR 1=1")
        ->assertSee('First expense')
        ->assertSee('Second expense')
        ->assertSee('2 expenses recorded')
        ->assertDontSee('Showing 2 of 2');
});

test('the total adds up every match, not just the rows on the current page', function () {
    $admin = User::factory()->admin()->create();

    foreach (range(1, 16) as $daysAgo) {
        filterableExpense(['expense_date' => now()->subDays($daysAgo)->format('Y-m-d'), 'amount' => 100]);
    }

    expenseListAs($admin)
        ->assertSee('Total of all expenses')
        ->assertSee('₱1,600.00')
        ->assertSee('16 expenses')
        ->assertDontSee('EXP-0016');
});

test('the total is exact to the centavo', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['amount' => '0.10']);
    filterableExpense(['amount' => '0.20']);

    expenseListAs($admin)->assertSee('₱0.30');

    filterableExpense(['amount' => '1234567.89']);

    expenseListAs($admin)->assertSee('₱1,234,568.19');
});

test('the total follows the filters and shows zero when nothing matches', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry', 'amount' => 1000]);
    filterableExpense(['category' => 'supplies', 'amount' => 250]);

    expenseListAs($admin)->assertSee('₱1,250.00');

    expenseListAs($admin)->set('categoryFilter', 'supplies')
        ->assertSee('Total of matching expenses')
        ->assertSee('₱250.00')
        ->assertDontSee('₱1,250.00');

    expenseListAs($admin)->set('search', 'zzzz')
        ->assertSee('No matching expenses')
        ->assertSee('₱0.00')
        ->assertSee('0 expenses');
});

test('the total says how much of it is unpaid', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['amount' => 1000, 'payment_status' => 'paid', 'payment_date' => now()->format('Y-m-d')]);
    filterableExpense(['amount' => 250]);

    expenseListAs($admin)->assertSee('₱1,250.00')->assertSee('₱250.00 of this is unpaid');

    expenseListAs($admin)->set('statusFilter', 'paid')
        ->assertSee('₱1,000.00')
        ->assertDontSee('of this is unpaid');
});

test('front desk sees and totals only the expenses they recorded', function () {
    $deskA = User::factory()->frontDesk()->create();
    $deskB = User::factory()->frontDesk()->create();
    filterableExpense(['description' => 'Spent by desk A', 'amount' => 300], $deskA);
    filterableExpense(['description' => 'Spent by desk B', 'amount' => 5000], $deskB);

    expenseListAs($deskA)
        ->assertSee('Spent by desk A')
        ->assertDontSee('Spent by desk B')
        ->assertSee('Total of all your expenses')
        ->assertSee('₱300.00')
        ->assertDontSee('₱5,300.00');

    expenseListAs($deskA)->set('search', 'desk B')
        ->assertDontSee('Spent by desk B')
        ->assertSee('No matching expenses')
        ->assertSee('₱0.00');
});

test('deleted expenses are not counted', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    filterableExpense(['amount' => 1000, 'description' => 'Kept expense']);
    $mistake = filterableExpense(['amount' => 400, 'description' => 'Mistaken entry']);

    expenseListAs($admin)->assertSee('₱1,400.00');

    $mistake->deleteUnpaid();

    expenseListAs($admin)->assertSee('₱1,000.00')->assertDontSee('Mistaken entry')->assertSee('1 expense');
});

test('the header counts the matches while filtering', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry']);
    filterableExpense(['category' => 'laundry']);
    filterableExpense(['category' => 'supplies']);

    expenseListAs($admin)->assertSee('3 expenses recorded');
    expenseListAs($admin)->set('categoryFilter', 'laundry')->assertSee('Showing 2 of 3 expenses');
});

test('reset clears the search and every filter', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['description' => 'First expense']);
    filterableExpense(['description' => 'Second expense', 'category' => 'supplies']);

    expenseListAs($admin)
        ->set('search', 'second')->set('categoryFilter', 'supplies')->set('statusFilter', 'unpaid')
        ->set('dateFrom', '2026-01-01')->set('dateTo', '2026-12-31')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('categoryFilter', '')
        ->assertSet('statusFilter', '')
        ->assertSet('dateFrom', '')
        ->assertSet('dateTo', '')
        ->assertSee('First expense')
        ->assertSee('Second expense');
});

test('no matches shows a helpful state, not the no expenses state', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense();

    expenseListAs($admin)->set('search', 'zzzz')
        ->assertSee('No matching expenses')
        ->assertDontSee('No expenses yet');
});

test('with no expenses at all there are no search controls or total', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/expenses')
        ->assertSee('No expenses yet')
        ->assertDontSee('Search by ID or description')
        ->assertDontSee('Total of all expenses');
});

test('search and filters are kept in the page address', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense(['category' => 'laundry', 'description' => 'Laundry bill']);
    filterableExpense(['category' => 'supplies', 'description' => 'Supply run']);

    Livewire::withQueryParams([
        'search' => 'bill', 'category' => 'laundry', 'status' => 'unpaid', 'from' => '2020-01-01', 'to' => '2099-12-31',
    ])->actingAs($admin)->test(ExpenseFilterList::class)
        ->assertSet('search', 'bill')
        ->assertSet('categoryFilter', 'laundry')
        ->assertSet('statusFilter', 'unpaid')
        ->assertSet('dateFrom', '2020-01-01')
        ->assertSet('dateTo', '2099-12-31')
        ->assertSee('Laundry bill')
        ->assertDontSee('Supply run');
});

test('every category appears in the dropdown', function () {
    $admin = User::factory()->admin()->create();
    filterableExpense();

    $page = expenseListAs($admin)->assertSee('All categories');

    foreach (\App\Enums\ExpenseCategory::cases() as $category) {
        $page->assertSee($category->label());
    }
});