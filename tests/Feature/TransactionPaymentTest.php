<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Livewire\Transactions\Payment;
use App\Livewire\Transactions\ServiceLines;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Each line is [status, price, discount]. Amounts are calculated before returning.
function paymentCase(array $lines, array $attributes = []): ServiceTransaction
{
    $transaction = ServiceTransaction::factory()->create($attributes);

    foreach ($lines as $line) {
        [$status, $price, $discount] = array_pad($line, 3, 0);

        TransactionDetail::factory()->create([
            'service_transaction_id' => $transaction->id,
            'service_price' => $price,
            'discount_amount' => $discount,
            'service_status' => $status,
            'net_amount' => 0,
            'commission' => 0,
        ]);
    }

    $transaction->recalculate();

    return $transaction->fresh();
}

function payAs(User $user, ServiceTransaction $transaction, ?string $expectedNet = null)
{
    return Livewire::actingAs($user)
        ->test(Payment::class, ['transaction' => $transaction])
        ->call('markPaid', $expectedNet ?? $transaction->net_amount);
}

test('the paid_by column exists and points to users', function () {
    $linked = collect(Schema::getForeignKeys('service_transactions'))->contains(
        fn ($fk) => $fk['columns'] === ['paid_by'] && $fk['foreign_table'] === 'users'
    );

    expect(Schema::hasColumn('service_transactions', 'paid_by'))->toBeTrue()
        ->and($linked)->toBeTrue();
});

test('guests cannot use the payment panel', function () {
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

    Livewire::test(Payment::class, ['transaction' => $transaction])->assertForbidden();
});

test('both admin and front desk can record a payment', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

        payAs($user, $transaction)->assertHasNoErrors();

        $fresh = $transaction->fresh();

        expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
            ->and($fresh->paid_by)->toBe($user->id);
    }
});

test('payment records the date and time and the staff member who received it', function () {
    $this->travelTo(now()->setTime(15, 30));
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

    payAs($user, $transaction);

    $fresh = $transaction->fresh();

    expect($fresh->paid_at->format('H:i'))->toBe('15:30')
        ->and($fresh->receiver->is($user))->toBeTrue();
});

test('recording payment confirms the amount and returns to the transaction page', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([
        [ServiceStatus::Completed, 500, 50],
        [ServiceStatus::Completed, 350],
        [ServiceStatus::Completed, 250],
    ]);

    payAs($user, $transaction)->assertRedirect(route('transactions.show', $transaction));

    expect(session('status'))->toContain('Payment of ₱1,050.00')->toContain($transaction->transaction_id);
});

test('payment does not change the amounts', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500, 50]]);

    payAs($user, $transaction);

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('500.00')
        ->and($fresh->discount_amount)->toBe('50.00')
        ->and($fresh->net_amount)->toBe('450.00');
});

test('payment is refused while services are pending or in progress', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([
        [ServiceStatus::Pending, 500],
        [ServiceStatus::Pending, 300],
        [ServiceStatus::Completed, 200],
    ]);

    payAs($user, $transaction)->assertSee('2 services are still pending or in progress.');

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($transaction->fresh()->paid_at)->toBeNull();
});

test('a single open service uses singular wording', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::InProgress, 500], [ServiceStatus::Completed, 200]]);

    payAs($user, $transaction)->assertSee('1 service is still pending or in progress.');

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('a transaction with no services cannot be paid', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([]);

    payAs($user, $transaction)->assertSee('Add at least one service before recording payment.');

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('a transaction with only cancelled services cannot be paid', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Cancelled, 500]]);

    payAs($user, $transaction)->assertSee('There is no completed service to charge for.');

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('cancelled services do not block payment and are not charged', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500], [ServiceStatus::Cancelled, 300]]);

    payAs($user, $transaction)->assertHasNoErrors();

    $fresh = $transaction->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->net_amount)->toBe('500.00');
});

test('a fully discounted transaction can be closed at zero', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500, 500]]);

    payAs($user, $transaction)->assertHasNoErrors();

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(session('status'))->toContain('Payment of ₱0.00');
});

test('a paid transaction cannot be paid again', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);
    $transaction->recordPayment($user, $transaction->net_amount);
    $first = $transaction->fresh();

    $other = User::factory()->admin()->create();

    payAs($other, $first)->assertSee('This transaction is already paid.');

    $after = $transaction->fresh();

    expect($after->paid_by)->toBe($user->id)
        ->and($after->paid_at->equalTo($first->paid_at))->toBeTrue();
});

test('a stale amount is refused and nothing is saved', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

    payAs($user, $transaction, '999.00')->assertSee('The amount due has changed.');

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($transaction->fresh()->paid_at)->toBeNull();
});

test('a malformed amount from the browser is refused', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

    foreach (['abc', '', '0', '-500'] as $bad) {
        payAs($user, $transaction, $bad)->assertSee('The amount due has changed.');
    }

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('payment locks the services', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);
    $line = $transaction->details()->first();

    payAs($user, $transaction);

    Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $transaction->fresh()])
        ->call('setDiscount', $line->id, '10')
        ->assertSee('This transaction is already paid');

    expect($line->fresh()->discount_amount)->toBe('0.00');
});

test('the payment fields cannot be set through mass assignment', function () {
    $user = User::factory()->frontDesk()->create();
    $this->actingAs($user);

    $transaction = ServiceTransaction::create([
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Test Customer',
        'service_location' => 'on_site',
        'payment_status' => 'paid',
        'paid_at' => now(),
        'paid_by' => $user->id,
    ]);

    expect($transaction->fresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($transaction->fresh()->paid_at)->toBeNull()
        ->and($transaction->fresh()->paid_by)->toBeNull();
});

test('a user who received a payment cannot be deleted', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]]);

    payAs($user, $transaction);

    expect(fn () => $user->delete())->toThrow(QueryException::class);
});

test('the model explains why a payment is not possible', function () {
    $user = User::factory()->frontDesk()->create();

    expect(fn () => paymentCase([])->recordPayment($user, '0.00'))
        ->toThrow(DomainException::class, 'Add at least one service');

    expect(paymentCase([[ServiceStatus::Pending, 500]])->paymentBlocker())->toContain('still pending or in progress')
        ->and(paymentCase([[ServiceStatus::Completed, 500]])->paymentBlocker())->toBeNull();
});

test('the page shows the amount due and a record payment button when payable', function () {
    $user = User::factory()->frontDesk()->create();
    paymentCase([[ServiceStatus::Completed, 500, 50]], ['created_by' => $user->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('Amount due')
        ->assertSee('₱450.00')
        ->assertSee('Record payment of ₱450.00')
        ->assertSee('Unpaid');
});

test('the page explains what is missing instead of showing the button', function () {
    $user = User::factory()->frontDesk()->create();
    paymentCase([[ServiceStatus::Pending, 500]], ['created_by' => $user->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('1 service is still pending or in progress.')
        ->assertDontSee('Record payment of');
});

test('the page shows the payment details once paid', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Completed, 500]], ['created_by' => $user->id]);
    $transaction->recordPayment($user, $transaction->net_amount);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('Amount paid')
        ->assertSee('Payment received.')
        ->assertSee('Paid on')
        ->assertSee('Payment received by')
        ->assertSee($user->name)
        ->assertDontSee('Record payment of');
});

test('every service change tells the payment panel to refresh', function () {
    $user = User::factory()->frontDesk()->create();
    $service = \App\Models\Service::factory()->create(['price' => 500]);

    // Adding a service
    $adding = paymentCase([]);
    Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $adding])
        ->set('service_id', (string) $service->id)
        ->set('quantity', '1')
        ->call('addService')
        ->assertDispatched('transaction-changed');

    // Setting a discount
    $discounting = paymentCase([[ServiceStatus::Pending, 500]]);
    Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $discounting])
        ->call('setDiscount', $discounting->details()->first()->id, '10')
        ->assertDispatched('transaction-changed');

    // Changing a status
    $changing = paymentCase([[ServiceStatus::Pending, 500]]);
    Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $changing])
        ->call('changeStatus', $changing->details()->first()->id, 'cancelled')
        ->assertDispatched('transaction-changed');

    // Removing a service
    $removing = paymentCase([[ServiceStatus::Pending, 500]]);
    Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $removing])
        ->call('removeLine', $removing->details()->first()->id)
        ->assertDispatched('transaction-changed');
});

test('the payment panel updates when the services change', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = paymentCase([[ServiceStatus::Pending, 500]]);

    $panel = Livewire::actingAs($user)->test(Payment::class, ['transaction' => $transaction])
        ->assertSee('1 service is still pending or in progress.')
        ->assertDontSee('Record payment of');

    $transaction->details()->update(['service_status' => ServiceStatus::Completed->value]);

    $panel->dispatch('transaction-changed')
        ->assertSee('Record payment of ₱500.00')
        ->assertDontSee('still pending or in progress');
});