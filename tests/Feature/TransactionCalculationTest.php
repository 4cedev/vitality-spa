<?php

use App\Enums\ServiceStatus;
use App\Livewire\Transactions\ServiceLines;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// A line whose amounts have NOT been calculated yet (net and commission at zero).
function rawLine(ServiceTransaction $transaction, float|int|string $price, float|int|string $discount = 0, array $extra = []): TransactionDetail
{
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage', 'price' => $price])->id,
        'service_price' => $price,
        'discount_amount' => $discount,
        'net_amount' => 0,
        'commission' => 0,
    ], $extra));
}

function discountLines(User $user, ServiceTransaction $transaction)
{
    return Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $transaction]);
}

test('a line net amount is its price minus its discount', function () {
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500, 50);

    $line->applyAmounts();

    expect($line->fresh()->net_amount)->toBe('450.00')
        ->and($line->fresh()->commission)->toBe('135.00');
});

test('commission is 30 percent of the net, rounded half up', function () {
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 33.35, 0);

    $line->applyAmounts();

    expect($line->fresh()->net_amount)->toBe('33.35')
        ->and($line->fresh()->commission)->toBe('10.01');
});

test('a discount larger than the price is clamped if bad data got in', function () {
    $transaction = ServiceTransaction::factory()->create();
    rawLine($transaction, 100, 150);

    $transaction->recalculate();

    $fresh = $transaction->fresh();

    expect($fresh->details->first()->net_amount)->toBe('0.00')
        ->and($fresh->total_amount)->toBe('100.00')
        ->and($fresh->discount_amount)->toBe('100.00')
        ->and($fresh->net_amount)->toBe('0.00');
});

test('the worked example from the project plan adds up', function () {
    $transaction = ServiceTransaction::factory()->create();
    rawLine($transaction, 500, 50);   // Swedish Massage
    rawLine($transaction, 350, 0);    // Foot Spa
    rawLine($transaction, 250, 0);    // Manicure

    $transaction->recalculate();

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('1100.00')
        ->and($fresh->discount_amount)->toBe('50.00')
        ->and($fresh->net_amount)->toBe('1050.00')
        ->and($fresh->details->pluck('net_amount')->all())->toBe(['450.00', '350.00', '250.00']);
});

test('the transaction discount is the sum of the line discounts and is not double counted', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $first = rawLine($transaction, 500);
    $second = rawLine($transaction, 400);
    $transaction->recalculate();

    $component = discountLines($user, $transaction);
    $component->call('setDiscount', $first->id, '50');
    $component->call('setDiscount', $second->id, '25.50');

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('900.00')
        ->and($fresh->discount_amount)->toBe('75.50')
        ->and($fresh->net_amount)->toBe('824.50');
});

test('adding a service calculates its amounts and the totals', function () {
    $user = User::factory()->frontDesk()->create();
    $service = Service::factory()->create(['price' => 500]);
    $transaction = ServiceTransaction::factory()->create();

    discountLines($user, $transaction)
        ->set('service_id', (string) $service->id)
        ->set('quantity', '1')
        ->call('addService');

    $line = $transaction->details()->first();
    $fresh = $transaction->fresh();

    expect($line->net_amount)->toBe('500.00')
        ->and($line->commission)->toBe('150.00')
        ->and($fresh->total_amount)->toBe('500.00')
        ->and($fresh->discount_amount)->toBe('0.00')
        ->and($fresh->net_amount)->toBe('500.00');
});

test('adding the same service several times multiplies the totals', function () {
    $user = User::factory()->frontDesk()->create();
    $service = Service::factory()->create(['price' => 500]);
    $transaction = ServiceTransaction::factory()->create();

    discountLines($user, $transaction)
        ->set('service_id', (string) $service->id)
        ->set('quantity', '3')
        ->call('addService');

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('1500.00')
        ->and($fresh->net_amount)->toBe('1500.00');
});

test('removing a service updates the totals', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $first = rawLine($transaction, 500, 50);
    $second = rawLine($transaction, 350);
    $transaction->recalculate();

    discountLines($user, $transaction)->call('removeLine', $first->id);

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('350.00')
        ->and($fresh->discount_amount)->toBe('0.00')
        ->and($fresh->net_amount)->toBe('350.00');
});

test('setting a discount updates the line, its commission and the totals', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    discountLines($user, $transaction)
        ->call('setDiscount', $line->id, '50')
        ->assertSee('Discount for Swedish Massage set to ₱50.00.');

    $fresh = $line->fresh();

    expect($fresh->discount_amount)->toBe('50.00')
        ->and($fresh->net_amount)->toBe('450.00')
        ->and($fresh->commission)->toBe('135.00')
        ->and($transaction->fresh()->total_amount)->toBe('500.00')
        ->and($transaction->fresh()->discount_amount)->toBe('50.00')
        ->and($transaction->fresh()->net_amount)->toBe('450.00');
});

test('a discount can equal the price', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    discountLines($user, $transaction)->call('setDiscount', $line->id, '500');

    expect($line->fresh()->net_amount)->toBe('0.00')
        ->and($line->fresh()->commission)->toBe('0.00')
        ->and($transaction->fresh()->net_amount)->toBe('0.00');
});

test('a discount cannot exceed the service price', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    discountLines($user, $transaction)
        ->call('setDiscount', $line->id, '500.01')
        ->assertSee('The discount cannot be more than the service price (₱500.00).');

    expect($line->fresh()->discount_amount)->toBe('0.00')
        ->and($transaction->fresh()->discount_amount)->toBe('0.00');
});

test('negative discounts are rejected', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    foreach (['-5', '-0.01', '₱-100'] as $bad) {
        discountLines($user, $transaction)
            ->call('setDiscount', $line->id, $bad)
            ->assertSee('The discount cannot be negative.');
    }

    expect($line->fresh()->discount_amount)->toBe('0.00');
});

test('invalid discount amounts are rejected', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    foreach (['abc', '1.234', '1e3', '1.2.3', '100000000', '5.'] as $bad) {
        discountLines($user, $transaction)
            ->call('setDiscount', $line->id, $bad)
            ->assertSee('Enter a valid discount amount');
    }

    expect($line->fresh()->discount_amount)->toBe('0.00');
});

test('pesos, commas and an empty box are understood', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 2000);
    $transaction->recalculate();

    discountLines($user, $transaction)->call('setDiscount', $line->id, '₱1,000.50');

    expect($line->fresh()->discount_amount)->toBe('1000.50')
        ->and($line->fresh()->net_amount)->toBe('999.50');

    discountLines($user, $transaction)
        ->call('setDiscount', $line->id, '')
        ->assertSee('Discount removed from Swedish Massage.');

    expect($line->fresh()->discount_amount)->toBe('0.00')
        ->and($line->fresh()->net_amount)->toBe('2000.00');
});

test('a discount can be applied to a service that is already in progress', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500, 0, ['service_status' => ServiceStatus::InProgress, 'started_at' => now()]);
    $transaction->recalculate();

    discountLines($user, $transaction)->call('setDiscount', $line->id, '100');

    expect($line->fresh()->net_amount)->toBe('400.00');
});

test('a cancelled service cannot be discounted', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500, 0, ['service_status' => ServiceStatus::Cancelled]);

    discountLines($user, $transaction)
        ->call('setDiscount', $line->id, '50')
        ->assertSee('A cancelled service cannot be discounted.');

    expect($line->fresh()->discount_amount)->toBe('0.00');
});

test('cancelled services are left out of the totals and earn no commission', function () {
    $transaction = ServiceTransaction::factory()->create();
    $kept = rawLine($transaction, 500);
    $cancelled = rawLine($transaction, 300, 0, ['service_status' => ServiceStatus::Cancelled]);

    $transaction->recalculate();

    expect($transaction->fresh()->total_amount)->toBe('500.00')
        ->and($transaction->fresh()->net_amount)->toBe('500.00')
        ->and($kept->fresh()->commission)->toBe('150.00')
        ->and($cancelled->fresh()->commission)->toBe('0.00');
});

test('discounts cannot be changed on a paid transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create();
    $line = rawLine($transaction, 500);

    discountLines($user, $transaction)
        ->call('setDiscount', $line->id, '50')
        ->assertSee('This transaction is already paid');

    expect($line->fresh()->discount_amount)->toBe('0.00');
});

test('a line from another transaction cannot be discounted from this one', function () {
    $user = User::factory()->frontDesk()->create();
    $mine = ServiceTransaction::factory()->create();
    $theirs = ServiceTransaction::factory()->create();
    $theirLine = rawLine($theirs, 500);

    discountLines($user, $mine)
        ->call('setDiscount', $theirLine->id, '50')
        ->assertSee('That service entry no longer exists.');

    expect($theirLine->fresh()->discount_amount)->toBe('0.00');
});

test('guests cannot discount, but admin and front desk can', function () {
    $transaction = ServiceTransaction::factory()->create();
    $line = rawLine($transaction, 500);
    $transaction->recalculate();

    Livewire::test(ServiceLines::class, ['transaction' => $transaction])->assertForbidden();

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        discountLines($user, $transaction)->call('setDiscount', $line->id, '10')->assertHasNoErrors();
    }

    expect($line->fresh()->discount_amount)->toBe('10.00');
});

test('totals cannot be sent from the browser', function () {
    foreach (['total_amount', 'discount_amount', 'net_amount', 'net', 'commission'] as $property) {
        expect(property_exists(ServiceLines::class, $property))->toBeFalse();
    }
});

test('a total that is too large is refused and nothing is saved', function () {
    $user = User::factory()->frontDesk()->create();
    $service = Service::factory()->create(['price' => 99999999.99]);
    $transaction = ServiceTransaction::factory()->create();

    discountLines($user, $transaction)
        ->set('service_id', (string) $service->id)
        ->set('quantity', '2')
        ->call('addService')
        ->assertSee('The transaction total would be too large.');

    expect($transaction->details()->count())->toBe(0)
        ->and($transaction->fresh()->total_amount)->toBe('0.00');
});

test('the page shows discount boxes, net amounts and the summary but never commission', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    rawLine($transaction, 500, 50);
    $transaction->recalculate();

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('Discount for Swedish Massage')
        ->assertSee('₱450.00')
        ->assertSee('Total amount (before discounts)')
        ->assertSee('Total discount')
        ->assertSee('Net amount')
        ->assertSee('₱500.00')
        ->assertSee('₱50.00')
        ->assertDontSee('Commission')
        ->assertDontSee('135.00');
});

test('a paid transaction shows discounts as plain text', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create(['created_by' => $user->id]);
    rawLine($transaction, 500, 50);
    $transaction->recalculate();

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertDontSee('Discount for Swedish Massage')
        ->assertSee('₱50.00');
});

test('the page notes when cancelled services are left out', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    rawLine($transaction, 500, 0, ['service_status' => ServiceStatus::Cancelled]);
    $transaction->recalculate();

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Cancelled services are not included in the totals.');
});

test('the recalculate command fixes transactions that were never calculated', function () {
    $transaction = ServiceTransaction::factory()->create();
    rawLine($transaction, 500, 50);
    rawLine($transaction, 350);

    expect($transaction->fresh()->total_amount)->toBe('0.00');

    $this->artisan('transactions:recalculate')->assertSuccessful();

    $fresh = $transaction->fresh();

    expect($fresh->total_amount)->toBe('850.00')
        ->and($fresh->discount_amount)->toBe('50.00')
        ->and($fresh->net_amount)->toBe('800.00')
        ->and($fresh->details->pluck('net_amount')->all())->toBe(['450.00', '350.00']);
});