<?php

use App\Enums\ServiceStatus;
use App\Livewire\Dashboard\Index as RecDashboard;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\DashboardStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-18 10:00:00'));
});

function recPage(?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())->test(RecDashboard::class);
}

function recTransaction(string $recordedAt, string $customer = 'Lara Mendoza', array $extra = []): ServiceTransaction
{
    return ServiceTransaction::factory()->create(array_merge([
        'transacted_at' => Carbon::parse($recordedAt),
        'primary_customer_name' => $customer,
    ], $extra));
}

function recLine(ServiceTransaction $transaction, ServiceStatus $status): TransactionDetail
{
    return TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id, 'service_status' => $status]);
}

test('both roles see the recent transactions section', function () {
    recTransaction('2026-12-17 09:00', 'Visible customer');

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('Recent transactions')
            ->assertSee('Visible customer')
            ->assertSee('Transaction ID')
            ->assertSee(route('transactions.index'), false);
    }
});

test('with no transactions a clear message and a way to start one are shown', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        recPage($user)
            ->assertSee('No transactions have been recorded yet.')
            ->assertSee('New transaction')
            ->assertSee(route('transactions.create'), false)
            ->assertDontSee('Transaction ID');
    }
});

test('the latest transactions appear first', function () {
    recTransaction('2026-12-10 09:00', 'Oldest customer');
    recTransaction('2026-12-17 16:00', 'Newest customer');
    recTransaction('2026-12-14 12:00', 'Middle customer');

    recPage()->assertSeeInOrder(['Newest customer', 'Middle customer', 'Oldest customer']);
});

test('transactions recorded at the same time show the later entry first', function () {
    recTransaction('2026-12-17 09:00', 'Entered first');
    recTransaction('2026-12-17 09:00', 'Entered second');

    recPage()->assertSeeInOrder(['Entered second', 'Entered first']);
});

test('they are ordered by the date recorded, not by the number or the payment date', function () {
    // The older transaction has the higher number and was paid today.
    recTransaction('2026-12-17 08:00', 'Recorded recently');
    recTransaction('2026-12-05 08:00', 'Recorded long ago', ['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-12-18 09:00')]);

    recPage()->assertSeeInOrder(['Recorded recently', 'Recorded long ago']);
});

test('only the latest ten are listed and the newest are the ones kept', function () {
    foreach (range(1, 12) as $i) {
        recTransaction('2026-12-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).' 09:00', 'Recent customer '.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
    }

    $page = recPage();

    expect($page->viewData('recent'))->toHaveCount(10);

    $page->assertSee('Recent customer 12')
        ->assertSee('Recent customer 03')
        ->assertDontSee('Recent customer 02')
        ->assertDontSee('Recent customer 01');
});

test('older transactions are listed too, not only today', function () {
    recTransaction('2026-11-02 09:00', 'Last month customer');

    recPage()->assertSee('Last month customer')->assertSee('Nov 2, 2026');
});

test('each row shows the id, customer, date, number of customers, net amount and payment status', function () {
    $transaction = recTransaction('2026-12-17 14:30', 'Lara Mendoza', ['number_of_customers' => 3, 'net_amount' => 1050]);

    $page = recPage()
        ->assertSee($transaction->transaction_id)
        ->assertSee('Lara Mendoza')
        ->assertSee('Dec 17, 2026')
        ->assertSee('2:30 PM')
        ->assertSee('Customers')
        ->assertSee('₱1,050.00')
        ->assertSee('Unpaid');

    $row = $page->viewData('recent')->first();

    expect($row->transaction_id)->toBe('ST-0001')
        ->and($row->primary_customer_name)->toBe('Lara Mendoza')
        ->and($row->transacted_at->format('Y-m-d H:i'))->toBe('2026-12-17 14:30')
        ->and($row->number_of_customers)->toBe(3)
        ->and($row->net_amount)->toBe('1050.00');
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    recTransaction('2026-12-17 09:00', 'Big customer', ['net_amount' => 1234567.5]);
    recTransaction('2026-12-17 10:00', 'Small customer', ['net_amount' => 0.5]);

    recPage()->assertSee('₱1,234,567.50')->assertSee('₱0.50');
});

test('the payment statuses match the database', function () {
    recTransaction('2026-12-15 09:00', 'Paid customer', ['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-12-15 10:00')]);
    recTransaction('2026-12-16 09:00', 'Unpaid customer');

    $page = recPage();

    foreach ($page->viewData('recent') as $row) {
        expect($row->payment_status->value)->toBe(DB::table('service_transactions')->where('id', $row->id)->value('payment_status'));
    }

    expect($page->viewData('recent')->pluck('payment_status.value', 'primary_customer_name')->all())
        ->toBe(['Unpaid customer' => 'unpaid', 'Paid customer' => 'paid']);
});

test('unpaid transactions say what is holding them up', function () {
    recTransaction('2026-12-17 09:00', 'No services customer');

    $two = recTransaction('2026-12-17 09:01', 'Two open customer');
    recLine($two, ServiceStatus::Pending);
    recLine($two, ServiceStatus::InProgress);

    recLine(recTransaction('2026-12-17 09:02', 'One open customer'), ServiceStatus::Pending);
    recLine(recTransaction('2026-12-17 09:03', 'All cancelled customer'), ServiceStatus::Cancelled);

    $ready = recTransaction('2026-12-17 09:04', 'Ready customer');
    recLine($ready, ServiceStatus::Completed);
    recLine($ready, ServiceStatus::Cancelled);

    recPage()
        ->assertSee('No services yet')
        ->assertSee('2 services not finished')
        ->assertSee('1 service not finished')
        ->assertSee('All services cancelled')
        ->assertSee('Ready for payment');
});

test('a paid transaction shows no note about what is holding it up', function () {
    $paid = recTransaction('2026-12-17 09:00', 'Paid customer', ['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-12-17 10:00')]);
    recLine($paid, ServiceStatus::Completed);

    recPage()->assertSee('Paid')->assertDontSee('Ready for payment')->assertDontSee('No services yet')->assertDontSee('not finished');
});

test('every row links to its own transaction details', function () {
    $first = recTransaction('2026-12-16 09:00', 'First customer');
    $second = recTransaction('2026-12-17 09:00', 'Second customer');

    $page = recPage()
        ->assertSee(route('transactions.show', $first), false)
        ->assertSee(route('transactions.show', $second), false);

    expect($page->viewData('recent')->pluck('transaction_id')->all())->toBe(['ST-0002', 'ST-0001']);

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/transactions/ST-0002')->assertOk()->assertSee('Second customer')->assertDontSee('First customer');
    $this->actingAs($admin)->get('/transactions/ST-0001')->assertOk()->assertSee('First customer')->assertDontSee('Second customer');
});

test('front desk sees the same recent transactions, with their amounts', function () {
    $desk = User::factory()->frontDesk()->create();
    recTransaction('2026-12-17 14:30', 'Lara Mendoza', ['number_of_customers' => 2, 'net_amount' => 800]);

    $this->actingAs($desk)->get('/dashboard')
        ->assertOk()
        ->assertSee('Lara Mendoza')
        ->assertSee('Net amount')
        ->assertSee('₱800.00')
        ->assertSee(route('transactions.show', ServiceTransaction::first()), false);

    expect(recPage($desk)->viewData('recent')->pluck('transaction_id')->all())
        ->toBe(recPage()->viewData('recent')->pluck('transaction_id')->all());
});

test('the table only loads the columns it needs', function () {
    recTransaction('2026-12-17 09:00', 'Lara Mendoza');

    $row = recPage()->viewData('recent')->first();

    expect(array_keys($row->getAttributes()))->toContain('transaction_id', 'primary_customer_name', 'transacted_at', 'number_of_customers', 'net_amount', 'payment_status')
        ->and(array_keys($row->getAttributes()))->not->toContain('paid_at', 'created_by', 'service_location');
});

test('the list updates when transactions change', function () {
    $page = recPage()->assertSee('No transactions have been recorded yet.');

    $transaction = recTransaction('2026-12-18 09:00', 'Fresh customer');
    $page->call('$refresh')->assertSee('Fresh customer')->assertDontSee('No transactions have been recorded yet.');

    expect($page->viewData('recent')->first()->payment_status->value)->toBe('unpaid');

    $transaction->forceFill(['payment_status' => 'paid', 'paid_at' => now()])->save();
    $page->call('$refresh');

    expect($page->viewData('recent')->first()->payment_status->value)->toBe('paid');

    recTransaction('2026-12-18 09:30', 'Even fresher customer');
    $page->call('$refresh')->assertSeeInOrder(['Even fresher customer', 'Fresh customer']);
});

test('the stats class returns the same list', function () {
    recTransaction('2026-12-10 09:00', 'Older customer');
    recTransaction('2026-12-17 09:00', 'Newer customer');

    $recent = (new DashboardStats)->recentTransactions();

    expect($recent->pluck('primary_customer_name')->all())->toBe(['Newer customer', 'Older customer'])
        ->and(DashboardStats::RECENT_LIMIT)->toBe(10);
});

test('html in customer names is escaped', function () {
    recTransaction('2026-12-17 09:00', '<script>alert(1)</script>');

    recPage()->assertDontSee('<script>alert(1)</script>', false);
});

test('the recent transactions use the same number of queries however many transactions there are', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/dashboard')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        $transaction = recTransaction('2026-12-1'.$i.' 09:00', "Small {$i}");
        recLine($transaction, ServiceStatus::Pending);
    }

    $small = $countQueries();

    foreach (range(1, 15) as $i) {
        $transaction = recTransaction('2026-11-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).' 09:00', "Large {$i}");
        recLine($transaction, ServiceStatus::Completed);
    }

    expect($countQueries())->toBe($small);
});