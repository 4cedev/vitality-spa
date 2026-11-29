<?php

use App\Enums\ServiceStatus;
use App\Livewire\Transactions\Create as CreateTransaction;
use App\Livewire\Transactions\Index as TransactionIndex;
use App\Livewire\Transactions\Payment as PayTransaction;
use App\Livewire\Transactions\ServiceLines as TransactionLines;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makeTransaction(string $customer, array $attributes = []): ServiceTransaction
{
    return ServiceTransaction::factory()->create(array_merge(['primary_customer_name' => $customer], $attributes));
}

function listTransactions(User $user)
{
    return Livewire::actingAs($user)->test(TransactionIndex::class);
}

function lineOn(ServiceTransaction $transaction, ServiceStatus $status, array $extra = []): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_status' => $status,
    ], $extra));
}

test('guests are sent to login', function () {
    $this->get('/transactions')->assertRedirect('/login');
});

test('both admin and front desk can browse every transaction', function () {
    makeTransaction('Maria Santos');

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/transactions')->assertOk()->assertSee('Maria Santos');
    }
});

test('the table shows the id, date, type, customer, customers and net amount', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos', [
        'transacted_at' => Carbon::parse('2026-11-10 14:30'),
        'number_of_customers' => 3,
        'net_amount' => 1050,
    ]);

    $this->actingAs($user)->get('/transactions')
        ->assertOk()
        ->assertSee('ST-0001')
        ->assertSee('Nov 10, 2026')
        ->assertSee('2:30 PM')
        ->assertSee('Walk-in')
        ->assertSee('Maria Santos')
        ->assertSee('₱1,050.00')
        ->assertSee('Unpaid')
        ->assertSee(route('transactions.show', ServiceTransaction::first()), false);
});

test('appointments show their scheduled time', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->appointment()->create(['primary_customer_name' => 'Ana Reyes']);

    $this->actingAs($user)->get('/transactions')
        ->assertSee('Appointment')
        ->assertSee('For '.$transaction->scheduled_at->format('M j, g:i A'));
});

test('the newest transactions come first', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Oldest Person', ['transacted_at' => Carbon::parse('2026-11-01 09:00')]);
    makeTransaction('Newest Person', ['transacted_at' => Carbon::parse('2026-11-20 09:00')]);
    makeTransaction('Middle Person', ['transacted_at' => Carbon::parse('2026-11-10 09:00')]);

    $this->actingAs($user)->get('/transactions')
        ->assertSeeInOrder(['Newest Person', 'Middle Person', 'Oldest Person']);
});

test('the list is paginated fifteen per page', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (range(1, 16) as $i) {
        makeTransaction("Customer {$i}", ['transacted_at' => now()->subMinutes(100 - $i)]);
    }

    listTransactions($user)
        ->assertSee('ST-0016')
        ->assertSee('ST-0002')
        ->assertDontSee('ST-0001');
});

test('an empty state shows when there are no transactions, without search controls', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/transactions')
        ->assertOk()
        ->assertSee('No transactions yet')
        ->assertSee(route('transactions.create'), false)
        ->assertDontSee('Search by ID or customer name');
});

test('the header counts transactions, and counts matches while filtering', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');
    makeTransaction('Ana Reyes');
    makeTransaction('Mario Dela Cruz');

    listTransactions($user)->assertSee('3 transactions recorded');
    listTransactions($user)->set('search', 'mar')->assertSee('Showing 2 of 3');
});

test('search finds transactions by transaction id', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');   // ST-0001
    makeTransaction('Ana Reyes');      // ST-0002

    listTransactions($user)->set('search', 'ST-0002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
    listTransactions($user)->set('search', 'st-0002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
    listTransactions($user)->set('search', '0002')->assertSee('Ana Reyes')->assertDontSee('Maria Santos');
});

test('search finds transactions by part of the customer name', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');
    makeTransaction('Ana Reyes');
    makeTransaction('Mario Dela Cruz');

    listTransactions($user)->set('search', 'mar')
        ->assertSee('Maria Santos')
        ->assertSee('Mario Dela Cruz')
        ->assertDontSee('Ana Reyes');
});

test('search ignores capital letters and extra spaces', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');
    makeTransaction('Ana Reyes');

    listTransactions($user)->set('search', '  MARIA   santos ')
        ->assertSee('Maria Santos')
        ->assertDontSee('Ana Reyes');
});

test('search finds a transaction that would be on another page', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (range(1, 16) as $i) {
        makeTransaction("Customer {$i}", ['transacted_at' => now()->subMinutes(100 - $i)]);
    }

    listTransactions($user)->set('search', 'ST-0001')->assertSee('ST-0001')->assertDontSee('ST-0016');
});

test('percent and underscore are searched literally', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');

    listTransactions($user)->set('search', '%')->assertSee('No matching transactions');
    listTransactions($user)->set('search', '_')->assertSee('No matching transactions');
});

test('the type filter shows only that type', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Walk In Person');
    ServiceTransaction::factory()->appointment()->create(['primary_customer_name' => 'Booked Person']);

    listTransactions($user)->set('typeFilter', 'appointment')
        ->assertSee('Booked Person')
        ->assertDontSee('Walk In Person');

    listTransactions($user)->set('typeFilter', 'walk_in')
        ->assertSee('Walk In Person')
        ->assertDontSee('Booked Person');
});

test('the payment status filter shows only that status', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Unpaid Person');
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Paid Person']);

    listTransactions($user)->set('statusFilter', 'paid')
        ->assertSee('Paid Person')
        ->assertDontSee('Unpaid Person');

    listTransactions($user)->set('statusFilter', 'unpaid')
        ->assertSee('Unpaid Person')
        ->assertDontSee('Paid Person');
});

test('search and filters work together', function () {
    $user = User::factory()->frontDesk()->create();
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Maria Paid']);
    makeTransaction('Maria Unpaid');
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Ana Paid']);

    listTransactions($user)->set('search', 'maria')->set('statusFilter', 'paid')
        ->assertSee('Maria Paid')
        ->assertDontSee('Maria Unpaid')
        ->assertDontSee('Ana Paid');
});

test('unknown filter values in the address are ignored', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');
    makeTransaction('Ana Reyes');

    listTransactions($user)->set('typeFilter', 'online')->set('statusFilter', "paid' OR 1=1")
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes')
        ->assertSee('2 transactions recorded')
        ->assertDontSee('Showing 2 of 2 transactions');
});

test('the date filter uses the from and to dates and includes both days', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Early Person', ['transacted_at' => Carbon::parse('2026-11-05 10:00')]);
    makeTransaction('Start Person', ['transacted_at' => Carbon::parse('2026-11-10 00:00')]);
    makeTransaction('End Person', ['transacted_at' => Carbon::parse('2026-11-12 23:30')]);
    makeTransaction('Late Person', ['transacted_at' => Carbon::parse('2026-11-20 10:00')]);

    listTransactions($user)->set('dateFrom', '2026-11-10')->set('dateTo', '2026-11-12')
        ->assertSee('Start Person')
        ->assertSee('End Person')
        ->assertDontSee('Early Person')
        ->assertDontSee('Late Person');
});

test('the date filter works with only a from date or only a to date', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Early Person', ['transacted_at' => Carbon::parse('2026-11-05 10:00')]);
    makeTransaction('Late Person', ['transacted_at' => Carbon::parse('2026-11-20 10:00')]);

    listTransactions($user)->set('dateFrom', '2026-11-10')
        ->assertSee('Late Person')->assertDontSee('Early Person');

    listTransactions($user)->set('dateTo', '2026-11-10')
        ->assertSee('Early Person')->assertDontSee('Late Person');
});

test('the today button shows only todays transactions', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Today Person', ['transacted_at' => now()]);
    makeTransaction('Yesterday Person', ['transacted_at' => now()->subDay()]);

    listTransactions($user)->call('filterToday')
        ->assertSet('dateFrom', now()->format('Y-m-d'))
        ->assertSet('dateTo', now()->format('Y-m-d'))
        ->assertSee('Today Person')
        ->assertDontSee('Yesterday Person');
});

test('impossible dates are ignored', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');

    listTransactions($user)->set('dateFrom', '2026-02-31')->set('dateTo', 'not a date')
        ->assertSee('Maria Santos')
        ->assertSee('1 transaction recorded')
        ->assertDontSee('Showing 1 of 1 transaction');
});

test('a from date later than the to date explains why nothing matches', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos', ['transacted_at' => Carbon::parse('2026-11-15 10:00')]);

    listTransactions($user)->set('dateFrom', '2026-11-20')->set('dateTo', '2026-11-10')
        ->assertSee('The From date is later than the To date')
        ->assertSee('No matching transactions');
});

test('reset clears the search and every filter', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Ana Reyes']);

    listTransactions($user)
        ->set('search', 'ana')->set('typeFilter', 'appointment')->set('statusFilter', 'paid')
        ->set('dateFrom', '2026-01-01')->set('dateTo', '2026-12-31')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('typeFilter', '')
        ->assertSet('statusFilter', '')
        ->assertSet('dateFrom', '')
        ->assertSet('dateTo', '')
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes');
});

test('no matches shows a helpful empty state, not the no transactions state', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('Maria Santos');

    listTransactions($user)->set('search', 'zzzz')
        ->assertSee('No matching transactions')
        ->assertDontSee('No transactions yet');
});

test('search and filters are kept in the page address', function () {
    $user = User::factory()->frontDesk()->create();
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Maria Paid']);
    makeTransaction('Maria Unpaid');

    Livewire::withQueryParams(['search' => 'maria', 'status' => 'paid', 'type' => 'walk_in', 'from' => '2026-01-01', 'to' => '2026-12-31'])
        ->actingAs($user)
        ->test(TransactionIndex::class)
        ->assertSet('search', 'maria')
        ->assertSet('statusFilter', 'paid')
        ->assertSet('typeFilter', 'walk_in')
        ->assertSet('dateFrom', '2026-01-01')
        ->assertSet('dateTo', '2026-12-31')
        ->assertSee('Maria Paid')
        ->assertDontSee('Maria Unpaid');
});

test('unpaid rows say what is holding them up', function () {
    $user = User::factory()->frontDesk()->create();

    makeTransaction('No Services Person');

    $open = makeTransaction('Two Open Person');
    lineOn($open, ServiceStatus::Pending);
    lineOn($open, ServiceStatus::InProgress, ['started_at' => now()]);

    $oneOpen = makeTransaction('One Open Person');
    lineOn($oneOpen, ServiceStatus::Pending);

    $cancelled = makeTransaction('All Cancelled Person');
    lineOn($cancelled, ServiceStatus::Cancelled);

    $ready = makeTransaction('Ready Person');
    lineOn($ready, ServiceStatus::Completed);
    lineOn($ready, ServiceStatus::Cancelled);

    listTransactions($user)
        ->assertSee('No services yet')
        ->assertSee('2 services not finished')
        ->assertSee('1 service not finished')
        ->assertSee('All services cancelled')
        ->assertSee('Ready for payment');
});

test('paid rows show the payment date and no hold-up note', function () {
    $this->travelTo(now()->setTime(15, 30));
    $user = User::factory()->frontDesk()->create();
    ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Paid Person']);

    listTransactions($user)
        ->assertSee('Paid')
        ->assertSee(now()->format('M j, g:i A'))
        ->assertDontSee('Ready for payment')
        ->assertDontSee('No services yet');
});

test('the discard message shows on the list', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)
        ->withSession(['status' => 'Transaction ST-0001 was discarded.'])
        ->get('/transactions')
        ->assertSee('Transaction ST-0001 was discarded.');
});

test('html in customer names is escaped', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('<script>alert(1)</script>');

    $this->actingAs($user)->get('/transactions')->assertDontSee('<script>alert(1)</script>', false);
});

test('the open button leads to the transaction details', function () {
    $user = User::factory()->frontDesk()->create();
    makeTransaction('First Person');
    $second = makeTransaction('Second Person');

    $this->actingAs($user)->get('/transactions')->assertSee(route('transactions.show', $second), false);

    $this->actingAs($user)->get('/transactions/ST-0002')
        ->assertOk()
        ->assertSee('Second Person')
        ->assertDontSee('First Person');
});

test('the details page shows every part of the transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);
    $massage = Service::factory()->create(['service_name' => 'Swedish Massage', 'price' => 500]);
    $spa = Service::factory()->create(['service_name' => 'Foot Spa', 'price' => 350]);
    $manicure = Service::factory()->create(['service_name' => 'Manicure', 'price' => 250]);

    $transaction = ServiceTransaction::factory()->appointment()->create([
        'primary_customer_name' => 'Lara Mendoza',
        'number_of_customers' => 3,
        'service_location' => \App\Enums\ServiceLocation::HotelService,
        'created_by' => $user->id,
    ]);

    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id, 'service_id' => $massage->id, 'assigned_employee_id' => $maria->id,
        'service_price' => 500, 'discount_amount' => 50, 'service_status' => ServiceStatus::Completed,
        'started_at' => now()->subHour(), 'ended_at' => now(),
    ]);
    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id, 'service_id' => $spa->id, 'assigned_employee_id' => $ana->id,
        'service_price' => 350, 'service_status' => ServiceStatus::Completed,
        'started_at' => now()->subHour(), 'ended_at' => now(),
    ]);
    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id, 'service_id' => $manicure->id,
        'service_price' => 250, 'service_status' => ServiceStatus::Cancelled,
    ]);

    $transaction->recalculate();
    $transaction->recordPayment($user, $transaction->fresh()->net_amount);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        // customer and transaction information
        ->assertSee('ST-0001')
        ->assertSee('Lara Mendoza')
        ->assertSee('Appointment')
        ->assertSee('Scheduled for')
        ->assertSee('Hotel Service')
        ->assertSee($user->name)
        // every service entry, its employee, price, discount and status
        ->assertSee('Swedish Massage')
        ->assertSee('Foot Spa')
        ->assertSee('Manicure')
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes')
        ->assertSee('Unassigned')
        ->assertSee('₱500.00')
        ->assertSee('₱50.00')
        ->assertSee('₱450.00')
        ->assertSee('Completed')
        ->assertSee('Cancelled')
        // overall amounts (the cancelled service is left out)
        ->assertSee('₱850.00')
        ->assertSee('₱800.00')
        // payment status and date
        ->assertSee('Paid')
        ->assertSee('Paid on')
        ->assertSee('Payment received by');
});

test('the transaction module works from beginning to end', function () {
    $frontDesk = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);
    $massage = Service::factory()->create(['service_name' => 'Swedish Massage', 'price' => 500, 'duration' => 60]);
    $spa = Service::factory()->create(['service_name' => 'Foot Spa', 'price' => 350, 'duration' => 45]);
    $manicure = Service::factory()->create(['service_name' => 'Manicure', 'price' => 250, 'duration' => 45]);

    // 1. The front desk starts a group transaction.
    Livewire::actingAs($frontDesk)->test(CreateTransaction::class)
        ->set('transaction_type', 'walk_in')
        ->set('primary_customer_name', 'Lara Mendoza')
        ->set('number_of_customers', '3')
        ->set('service_location', 'on_site')
        ->call('save')
        ->assertHasNoErrors();

    $transaction = ServiceTransaction::first();

    expect($transaction->transaction_id)->toBe('ST-0001')
        ->and($transaction->created_by)->toBe($frontDesk->id);

    // 2. It appears in the list, not ready for payment yet.
    listTransactions($admin)->assertSee('ST-0001')->assertSee('Lara Mendoza')->assertSee('No services yet');

    // 3. Services are added, each with its own employee, and a discount is given.
    $lines = Livewire::actingAs($frontDesk)->test(TransactionLines::class, ['transaction' => $transaction]);

    foreach ([$massage, $spa, $manicure] as $service) {
        $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');
    }

    [$first, $second, $third] = $transaction->details()->get()->all();

    $lines->call('assignEmployee', $first->id, (string) $maria->id);
    $lines->call('assignEmployee', $second->id, (string) $ana->id);
    $lines->call('assignEmployee', $third->id, (string) $maria->id);
    $lines->call('setDiscount', $first->id, '50');

    expect($transaction->fresh()->total_amount)->toBe('1100.00')
        ->and($transaction->fresh()->discount_amount)->toBe('50.00')
        ->and($transaction->fresh()->net_amount)->toBe('1050.00');

    // 4. Payment is not possible while services are unfinished.
    Livewire::actingAs($frontDesk)->test(PayTransaction::class, ['transaction' => $transaction->fresh()])
        ->call('markPaid', '1050.00')
        ->assertSee('3 services are still pending or in progress.');

    listTransactions($admin)->assertSee('3 services not finished');

    // 5. Each service is started and completed.
    foreach ([$first, $second, $third] as $line) {
        $lines->call('changeStatus', $line->id, 'in_progress');
        $lines->call('changeStatus', $line->id, 'completed');
    }

    listTransactions($admin)->assertSee('Ready for payment');

    // 6. The transaction is paid.
    Livewire::actingAs($frontDesk)->test(PayTransaction::class, ['transaction' => $transaction->fresh()])
        ->call('markPaid', $transaction->fresh()->net_amount)
        ->assertHasNoErrors();

    // 7. It can be found by ID and by name, and filtered by payment status.
    listTransactions($admin)->set('search', 'ST-0001')->assertSee('Lara Mendoza')->assertSee('₱1,050.00');
    listTransactions($admin)->set('search', 'lara')->assertSee('ST-0001');
    listTransactions($admin)->set('statusFilter', 'paid')->assertSee('Lara Mendoza');
    listTransactions($admin)->set('statusFilter', 'unpaid')->assertSee('No matching transactions');

    // 8. Its details page shows the complete record.
    $this->actingAs($admin)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('Lara Mendoza')
        ->assertSee('Swedish Massage')
        ->assertSee('Foot Spa')
        ->assertSee('Manicure')
        ->assertSee('Maria Santos')
        ->assertSee('Ana Reyes')
        ->assertSee('₱1,100.00')
        ->assertSee('₱1,050.00')
        ->assertSee('Paid on')
        ->assertSee($frontDesk->name);

    // 9. A paid transaction is locked.
    $lines->call('setDiscount', $first->id, '10')->assertSee('This transaction is already paid');

    expect($first->fresh()->discount_amount)->toBe('50.00');
});