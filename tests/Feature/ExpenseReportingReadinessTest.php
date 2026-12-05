<?php

use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2027-04-01 12:00:00'));
});

function reportExpense(string $date, string|int|float $amount = 100, array $extra = []): Expense
{
    return Expense::factory()->create(array_merge(['expense_date' => $date, 'amount' => $amount], $extra));
}

test('the date columns are plain dates and the columns reports use are indexed', function () {
    $columns = collect(Schema::getColumns('expenses'))->keyBy('name');

    expect($columns['expense_date']['type_name'])->toBe('date')
        ->and($columns['payment_date']['type_name'])->toBe('date');

    $indexed = fn (array $cols) => collect(Schema::getIndexes('expenses'))->contains(fn ($index) => $index['columns'] === $cols);

    foreach (['expense_date', 'category', 'payment_status', 'payment_date'] as $name) {
        expect($indexed([$name]))->toBeTrue();
    }
});

test('dates are stored as plain dates with no time part', function () {
    reportExpense('2026-11-30', 100, ['payment_status' => 'paid', 'payment_date' => '2026-11-30']);

    $row = DB::table('expenses')->first();

    expect((string) $row->expense_date)->toBe('2026-11-30')
        ->and((string) $row->payment_date)->toBe('2026-11-30');
});

test('spent between includes both end dates and excludes the days around them', function () {
    reportExpense('2026-10-31', 1, ['description' => 'The day before']);
    reportExpense('2026-11-01', 10, ['description' => 'First day']);
    reportExpense('2026-11-15', 100, ['description' => 'Middle']);
    reportExpense('2026-11-30', 1000, ['description' => 'Last day']);
    reportExpense('2026-12-01', 10000, ['description' => 'The day after']);

    $names = Expense::spentBetween('2026-11-01', '2026-11-30')->orderBy('expense_date')->pluck('description')->all();

    expect($names)->toBe(['First day', 'Middle', 'Last day'])
        ->and(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))->toBe(111000);
});

test('spending is grouped by the expense date, not by when it was entered', function () {
    reportExpense('2026-11-30', 500, ['created_at' => Carbon::parse('2026-12-01 00:05:00')]);
    reportExpense('2026-10-15', 700, ['created_at' => Carbon::parse('2026-11-20 09:00:00')]);

    expect(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))->toBe(50000)
        ->and(Expense::sumCents(Expense::spentBetween('2026-10-01', '2026-10-31')))->toBe(70000);
});

test('month and year boundaries are handled', function () {
    reportExpense('2026-12-31', 100);
    reportExpense('2027-01-01', 200);
    reportExpense('2027-02-28', 300);
    reportExpense('2027-03-01', 400);

    expect(Expense::sumCents(Expense::spentBetween('2026-12-01', '2026-12-31')))->toBe(10000)
        ->and(Expense::sumCents(Expense::spentBetween('2027-01-01', '2027-01-31')))->toBe(20000)
        ->and(Expense::sumCents(Expense::spentBetween('2027-02-01', '2027-02-28')))->toBe(30000)
        ->and(Expense::sumCents(Expense::spentBetween('2026-12-31', '2027-01-01')))->toBe(30000);
});

test('dates can be given as text or as dates and mean the same thing', function () {
    reportExpense('2026-11-10', 250);
    reportExpense('2026-11-20', 750);

    $text = Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30'));
    $carbon = Expense::sumCents(Expense::spentBetween(Carbon::parse('2026-11-01')->startOfMonth(), Carbon::parse('2026-11-30')->endOfMonth()));

    expect($text)->toBe(100000)->and($carbon)->toBe($text);
});

test('deleted expenses are left out of every report query', function () {
    $this->actingAs(User::factory()->admin()->create());
    reportExpense('2026-11-10', 1000);
    reportExpense('2026-11-11', 400)->deleteUnpaid();

    expect(Expense::spentBetween('2026-11-01', '2026-11-30')->count())->toBe(1)
        ->and(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))->toBe(100000)
        ->and(Expense::sumCents(Expense::query()))->toBe(100000);
});

test('paid between uses the payment date and ignores unpaid expenses', function () {
    // Spent in October, paid in November.
    reportExpense('2026-10-28', 900, ['payment_status' => 'paid', 'payment_date' => '2026-11-02']);
    // Spent and paid in November.
    reportExpense('2026-11-10', 300, ['payment_status' => 'paid', 'payment_date' => '2026-11-10']);
    // Spent in November, not paid yet.
    reportExpense('2026-11-12', 5000);

    expect(Expense::sumCents(Expense::paidBetween('2026-11-01', '2026-11-30')))->toBe(120000)
        ->and(Expense::sumCents(Expense::spentBetween('2026-11-01', '2026-11-30')))->toBe(530000)
        ->and(Expense::sumCents(Expense::spentBetween('2026-10-01', '2026-10-31')))->toBe(90000)
        ->and(Expense::paidBetween('2026-10-01', '2026-10-31')->count())->toBe(0);
});

test('the total is exact to the centavo and ignores ordering', function () {
    reportExpense('2026-11-10', '0.10');
    reportExpense('2026-11-11', '0.20');
    reportExpense('2026-11-12', '1234567.89');

    expect(Expense::sumCents(Expense::query()))->toBe(123456819)
        ->and(Expense::sumCents(Expense::query()->orderByDesc('expense_date')->orderBy('id')))->toBe(123456819)
        ->and(Expense::sumCents(Expense::spentBetween('2020-01-01', '2020-01-31')))->toBe(0);
});

test('spending can be grouped by category for a month', function () {
    reportExpense('2026-11-05', 1200.5, ['category' => 'laundry']);
    reportExpense('2026-11-20', 800, ['category' => 'laundry']);
    reportExpense('2026-11-12', 6500, ['category' => 'utilities']);
    reportExpense('2026-10-31', 500, ['category' => 'laundry']);

    $byCategory = Expense::spentBetween('2026-11-01', '2026-11-30')
        ->toBase()
        ->selectRaw('category, COUNT(*) as matched, SUM(ROUND(amount * 100)) as cents')
        ->groupBy('category')
        ->orderBy('category')
        ->get()
        ->mapWithKeys(fn ($row) => [$row->category => [(int) $row->matched, (int) round((float) $row->cents)]])
        ->all();

    expect($byCategory)->toBe([
        'laundry' => [2, 200050],
        'utilities' => [1, 650000],
    ]);
});

test('the list total always agrees with the reporting query', function () {
    $admin = User::factory()->admin()->create();
    reportExpense('2026-11-05', 1200.5, ['category' => 'laundry']);
    reportExpense('2026-11-20', 800, ['category' => 'laundry']);
    reportExpense('2026-11-12', 6500, ['category' => 'utilities']);
    reportExpense('2026-10-31', 500, ['category' => 'laundry']);

    $reported = Expense::sumCents(Expense::query()->where('category', 'laundry')->spentBetween('2026-11-01', '2026-11-30'));

    Livewire::actingAs($admin)->test(\App\Livewire\Expenses\Index::class)
        ->set('categoryFilter', 'laundry')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-30')
        ->assertSee('₱'.number_format($reported / 100, 2))
        ->assertSee('₱2,000.50');

    expect($reported)->toBe(200050);
});

test('paid and unpaid spending can be split with the scopes', function () {
    reportExpense('2026-11-05', 1000, ['payment_status' => 'paid', 'payment_date' => '2026-11-05']);
    reportExpense('2026-11-06', 250);

    $november = fn () => Expense::spentBetween('2026-11-01', '2026-11-30');

    expect(Expense::sumCents($november()->paid()))->toBe(100000)
        ->and(Expense::sumCents($november()->unpaid()))->toBe(25000);
});