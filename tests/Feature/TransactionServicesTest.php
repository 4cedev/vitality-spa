<?php

use App\Livewire\Transactions\ServiceLines;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function catalogService(string $name = 'Swedish Massage', ?int $duration = 60, float|int $price = 600, string $category = 'Massage Services'): Service
{
    $cat = ServiceCategory::firstOrCreate(['category_name' => $category]);

    return Service::create([
        'service_category_id' => $cat->id,
        'service_name' => $name,
        'duration' => $duration,
        'price' => $price,
    ]);
}

function linesFor(User $user, ServiceTransaction $transaction)
{
    return Livewire::actingAs($user)->test(ServiceLines::class, ['transaction' => $transaction]);
}

function addLine($component, Service $service, string|int $quantity = 1)
{
    return $component
        ->set('service_id', (string) $service->id)
        ->set('quantity', (string) $quantity)
        ->call('addService');
}

test('guests cannot use the service lines component', function () {
    $transaction = ServiceTransaction::factory()->create();

    Livewire::test(ServiceLines::class, ['transaction' => $transaction])->assertForbidden();
});

test('both admin and front desk can add a service to a transaction', function () {
    $service = catalogService();

    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $transaction = ServiceTransaction::factory()->create();

        addLine(linesFor($user, $transaction), $service)->assertHasNoErrors();

        expect($transaction->details()->count())->toBe(1);
    }
});

test('a line stores the service, its price and duration, and starts pending', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('Swedish Massage', 60, 600);
    $transaction = ServiceTransaction::factory()->create();

    addLine(linesFor($user, $transaction), $service)
        ->assertHasNoErrors()
        ->assertSee('Swedish Massage was added.');

    $detail = $transaction->details()->first();

    expect($detail->service_id)->toBe($service->id)
        ->and($detail->duration)->toBe(60)
        ->and($detail->service_price)->toBe('600.00')
        ->and($detail->service_status->value)->toBe('pending')
        ->and($detail->assigned_employee_id)->toBeNull()
        ->and($detail->started_at)->toBeNull()
        ->and($detail->ended_at)->toBeNull();
});

test('a service with no fixed duration is stored without one', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('Consultation', null, 200);
    $transaction = ServiceTransaction::factory()->create();

    addLine(linesFor($user, $transaction), $service)->assertHasNoErrors();

    expect($transaction->details()->first()->duration)->toBeNull();
});

test('the price is a snapshot and later price changes do not affect existing lines', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('Swedish Massage', 60, 600);
    $transaction = ServiceTransaction::factory()->create();
    $component = linesFor($user, $transaction);

    addLine($component, $service);
    $service->update(['price' => 900]);
    addLine($component, $service);

    $details = $transaction->details()->get();

    expect($details[0]->service_price)->toBe('600.00')
        ->and($details[1]->service_price)->toBe('900.00');
});

test('the same service can be added more than once', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();
    $component = linesFor($user, $transaction);

    addLine($component, $service);
    addLine($component, $service);

    expect($transaction->details()->count())->toBe(2)
        ->and($transaction->details()->pluck('service_id')->unique()->count())->toBe(1);
});

test('a quantity adds that many separate lines', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();

    addLine(linesFor($user, $transaction), $service, 3)
        ->assertHasNoErrors()
        ->assertSee('Swedish Massage was added 3 times.');

    expect($transaction->details()->count())->toBe(3);
});

test('one transaction can hold different services together', function () {
    $user = User::factory()->frontDesk()->create();
    $massage = catalogService('Swedish Massage', 60, 600);
    $scrub = catalogService('Sea Salt Body Scrub', 90, 900, 'Body Scrub Services');
    $transaction = ServiceTransaction::factory()->create(['number_of_customers' => 2]);
    $component = linesFor($user, $transaction);

    addLine($component, $massage);
    addLine($component, $scrub);

    expect($transaction->details()->pluck('service_id')->all())->toBe([$massage->id, $scrub->id]);
});

test('the form resets after adding', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();

    addLine(linesFor($user, $transaction), $service, 2)
        ->assertSet('service_id', '')
        ->assertSet('quantity', '1');
});

test('a service must be chosen and must exist', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();

    linesFor($user, $transaction)->set('service_id', '')->call('addService')
        ->assertHasErrors(['service_id' => 'required']);

    linesFor($user, $transaction)->set('service_id', '9999')->call('addService')
        ->assertHasErrors(['service_id' => 'exists']);

    linesFor($user, $transaction)->set('service_id', 'abc')->call('addService')
        ->assertHasErrors(['service_id']);

    expect($transaction->details()->count())->toBe(0);
});

test('the quantity must be a whole number from 1 to 20', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();

    foreach (['', '0', '-1', '21', '1.5', 'abc'] as $bad) {
        addLine(linesFor($user, $transaction), $service, $bad)->assertHasErrors(['quantity']);
    }

    expect($transaction->details()->count())->toBe(0);

    addLine(linesFor($user, $transaction), $service, 20)->assertHasNoErrors();

    expect($transaction->details()->count())->toBe(20);
});

test('a transaction holds at most 50 services', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();
    TransactionDetail::factory()->count(49)->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
    ]);

    addLine(linesFor($user, $transaction), $service, 2)
        ->assertSee('A transaction can hold at most 50 services.');

    expect($transaction->details()->count())->toBe(49);

    addLine(linesFor($user, $transaction), $service, 1)->assertHasNoErrors();

    expect($transaction->details()->count())->toBe(50);

    addLine(linesFor($user, $transaction), $service, 1)
        ->assertSee('A transaction can hold at most 50 services.');

    expect($transaction->details()->count())->toBe(50);
});

test('services cannot be added to a paid transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->paid()->create();

    addLine(linesFor($user, $transaction), $service)
        ->assertSee('This transaction is already paid');

    expect($transaction->details()->count())->toBe(0);
});

test('a pending line can be removed and the others stay', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create();
    [$first, $second, $third] = TransactionDetail::factory()->count(3)->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
    ]);

    linesFor($user, $transaction)->call('removeLine', $second->id)
        ->assertSee('Swedish Massage was removed.');

    expect($transaction->details()->pluck('id')->all())->toBe([$first->id, $third->id]);
});

test('a line that has started cannot be removed', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $detail = TransactionDetail::factory()->inProgress()->create(['service_transaction_id' => $transaction->id]);

    linesFor($user, $transaction)->call('removeLine', $detail->id)
        ->assertSee('Only services that have not started can be removed.');

    expect($transaction->details()->count())->toBe(1);
});

test('a line cannot be removed from a paid transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create();
    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id]);

    linesFor($user, $transaction)->call('removeLine', $transaction->details()->first()->id)
        ->assertSee('This transaction is already paid');

    expect($transaction->details()->count())->toBe(1);
});

test('a line from another transaction cannot be removed', function () {
    $user = User::factory()->frontDesk()->create();
    $mine = ServiceTransaction::factory()->create();
    $theirs = ServiceTransaction::factory()->create();
    $theirLine = TransactionDetail::factory()->create(['service_transaction_id' => $theirs->id]);

    linesFor($user, $mine)->call('removeLine', $theirLine->id)
        ->assertSee('That service entry no longer exists.');

    expect($theirs->details()->count())->toBe(1);
});

test('the transaction page lists each service with its details', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('Swedish Massage', 60, 600);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
        'duration' => 60,
        'service_price' => 600,
    ]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('Swedish Massage')
        ->assertSee('S-001')
        ->assertSee('Massage Services')
        ->assertSee('60 minutes')
        ->assertSee('₱600.00')
        ->assertSee('Pending')
        ->assertSee('Remove')
        ->assertSee('1 of 50 service entries');
});

test('the totals add up every line', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('Swedish Massage', 60, 600);
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->count(2)->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
        'service_price' => 600,
    ]);
    $transaction->recalculate();

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Total amount (before discounts)')
        ->assertSee('₱1,200.00');
});

test('the picker lists services with category, duration and price', function () {
    $user = User::factory()->frontDesk()->create();
    catalogService('Swedish Massage', 60, 600);
    catalogService('Consultation', null, 200, 'Wellness Services');
    ServiceTransaction::factory()->create(['created_by' => $user->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('Select a service')
        ->assertSee('Swedish Massage (S-001)')
        ->assertSee('Massage Services')
        ->assertSee('60 min')
        ->assertSee('₱600.00')
        ->assertSee('no fixed time')
        ->assertSee('Wellness Services');
});

test('the page says so when there are no services to choose from', function () {
    $user = User::factory()->frontDesk()->create();
    ServiceTransaction::factory()->create(['created_by' => $user->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('No services are available to add.')
        ->assertDontSee('Select a service');
});

test('a paid transaction shows services as locked', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->paid()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('This transaction is paid, so its services can no longer be changed.')
        ->assertDontSee('Select a service')
        ->assertDontSee('Remove');
});

test('only pending lines show a remove button', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->inProgress()->create(['service_transaction_id' => $transaction->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('In Progress')
        ->assertDontSee('Remove');
});

test('the discard button disappears once a service is added', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertSee('No services have been added yet')
        ->assertSee('Discard transaction');

    addLine(linesFor($user, $transaction), $service);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertDontSee('No services have been added yet')
        ->assertDontSee('Discard transaction');
});

test('html in service names is escaped', function () {
    $user = User::factory()->frontDesk()->create();
    $service = catalogService('<script>alert(1)</script>');
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id, 'service_id' => $service->id]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false);
});

test('isOpen is true until the transaction is paid', function () {
    expect(ServiceTransaction::factory()->create()->isOpen())->toBeTrue()
        ->and(ServiceTransaction::factory()->paid()->create()->isOpen())->toBeFalse();
});