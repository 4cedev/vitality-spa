<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceLocation;
use App\Enums\TransactionType;
use App\Livewire\Transactions\Create;
use App\Livewire\Transactions\Discard;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function startTransaction(User $user, array $values = [])
{
    $values = array_merge([
        'transaction_type' => 'walk_in',
        'primary_customer_name' => 'Maria Santos',
        'number_of_customers' => '1',
        'service_location' => 'on_site',
    ], $values);

    $component = Livewire::actingAs($user)->test(Create::class);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component->call('save');
}

test('guests are sent to login', function () {
    $this->get('/transactions/create')->assertRedirect('/login');
    $this->get('/transactions')->assertRedirect('/login');
});

test('both admin and front desk can open the new transaction form', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/transactions/create')
            ->assertOk()
            ->assertSee('Create transaction')
            ->assertSee('Walk-in')
            ->assertSee('Appointment')
            ->assertSee('On-Site')
            ->assertSee('Home Service')
            ->assertSee('Hotel Service');
    }
});

test('a walk-in transaction can be created', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user)
        ->assertHasNoErrors()
        ->assertRedirect(route('transactions.show', ServiceTransaction::query()->latest('id')->first() ?? 'ST-0001'));

    $transaction = ServiceTransaction::first();

    expect($transaction->transaction_id)->toBe('ST-0001')
        ->and($transaction->transaction_type)->toBe(TransactionType::WalkIn)
        ->and($transaction->primary_customer_name)->toBe('Maria Santos')
        ->and($transaction->number_of_customers)->toBe(1)
        ->and($transaction->service_location)->toBe(ServiceLocation::OnSite)
        ->and($transaction->scheduled_at)->toBeNull()
        ->and($transaction->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($transaction->total_amount)->toBe('0.00')
        ->and($transaction->details)->toHaveCount(0)
        ->and(session('status'))->toContain('ST-0001')->toContain('Maria Santos');
});

test('the signed in user is recorded as the creator', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user)->assertHasNoErrors();

    $transaction = ServiceTransaction::first();

    expect($transaction->created_by)->toBe($user->id)
        ->and($transaction->creator->is($user))->toBeTrue();
});

test('the transaction time is recorded automatically', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user)->assertHasNoErrors();

    expect(abs(ServiceTransaction::first()->transacted_at->diffInSeconds(now())))->toBeLessThan(15);
});

test('transaction ids are generated one after another', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user);
    startTransaction($user, ['primary_customer_name' => 'Ana Reyes']);

    expect(ServiceTransaction::orderBy('id')->pluck('transaction_id')->all())->toBe(['ST-0001', 'ST-0002']);
});

test('an appointment needs a scheduled date and time', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['transaction_type' => 'appointment', 'scheduled_at' => ''])
        ->assertHasErrors(['scheduled_at' => 'required']);

    expect(ServiceTransaction::count())->toBe(0);
});

test('an appointment can be created with a future schedule', function () {
    $user = User::factory()->frontDesk()->create();
    $when = now()->addDay()->setTime(14, 30);

    startTransaction($user, ['transaction_type' => 'appointment', 'scheduled_at' => $when->format('Y-m-d\TH:i')])
        ->assertHasNoErrors();

    $transaction = ServiceTransaction::first();

    expect($transaction->transaction_type)->toBe(TransactionType::Appointment)
        ->and($transaction->scheduled_at->format('Y-m-d H:i'))->toBe($when->format('Y-m-d H:i'));
});

test('the scheduled time must be valid, not in the past and within a year', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['not a date', '2026-02-31T10:00', now()->subDays(2)->format('Y-m-d\TH:i'), now()->addYears(2)->format('Y-m-d\TH:i')] as $bad) {
        startTransaction($user, ['transaction_type' => 'appointment', 'scheduled_at' => $bad])
            ->assertHasErrors(['scheduled_at']);
    }

    expect(ServiceTransaction::count())->toBe(0);

    startTransaction($user, ['transaction_type' => 'appointment', 'scheduled_at' => now()->startOfDay()->format('Y-m-d\TH:i')])
        ->assertHasNoErrors();
});

test('a walk-in ignores any scheduled time', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['transaction_type' => 'walk_in', 'scheduled_at' => now()->addDay()->format('Y-m-d\TH:i')])
        ->assertHasNoErrors();

    expect(ServiceTransaction::first()->scheduled_at)->toBeNull();
});

test('the scheduled field only shows for appointments', function () {
    $user = User::factory()->frontDesk()->create();

    Livewire::actingAs($user)->test(Create::class)
        ->assertDontSee('Scheduled date/time')
        ->set('transaction_type', 'appointment')
        ->assertSee('Scheduled date/time')
        ->set('transaction_type', 'walk_in')
        ->assertDontSee('Scheduled date/time');
});

test('the customer name is required and validated', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['primary_customer_name' => '   '])->assertHasErrors(['primary_customer_name' => 'required']);
    startTransaction($user, ['primary_customer_name' => 'A'])->assertHasErrors(['primary_customer_name' => 'min']);
    startTransaction($user, ['primary_customer_name' => str_repeat('a', 151)])->assertHasErrors(['primary_customer_name' => 'max']);
    startTransaction($user, ['primary_customer_name' => '<script>alert(1)</script>'])->assertHasErrors(['primary_customer_name' => 'regex']);

    expect(ServiceTransaction::count())->toBe(0);
});

test('customer names are trimmed, spaces collapsed, and normal names accepted', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['primary_customer_name' => "   Maria   Dela  Cruz-O'Brien Jr.  "])->assertHasNoErrors();

    expect(ServiceTransaction::first()->primary_customer_name)->toBe("Maria Dela Cruz-O'Brien Jr.");
});

test('the number of customers must be a whole number from 1 to 50', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['', '0', '-1', '51', '1.5', 'abc'] as $bad) {
        startTransaction($user, ['number_of_customers' => $bad])->assertHasErrors(['number_of_customers']);
    }

    expect(ServiceTransaction::count())->toBe(0);

    startTransaction($user, ['number_of_customers' => '50'])->assertHasNoErrors();

    expect(ServiceTransaction::first()->number_of_customers)->toBe(50);
});

test('forged types and locations are rejected', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['transaction_type' => 'online'])->assertHasErrors(['transaction_type']);
    startTransaction($user, ['service_location' => 'office'])->assertHasErrors(['service_location']);

    expect(ServiceTransaction::count())->toBe(0);
});

test('each service location can be chosen', function () {
    $user = User::factory()->frontDesk()->create();

    foreach (['on_site', 'home_service', 'hotel_service'] as $location) {
        startTransaction($user, ['service_location' => $location])->assertHasNoErrors();
    }

    expect(ServiceTransaction::orderBy('id')->pluck('service_location')->map->value->all())
        ->toBe(['on_site', 'home_service', 'hotel_service']);
});

test('a failed form saves nothing', function () {
    $user = User::factory()->frontDesk()->create();

    startTransaction($user, ['primary_customer_name' => '', 'number_of_customers' => '0'])->assertHasErrors();

    expect(ServiceTransaction::count())->toBe(0);
});

test('the transaction page shows the saved information', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->appointment()->create([
        'primary_customer_name' => 'Maria Santos',
        'number_of_customers' => 3,
        'service_location' => ServiceLocation::HotelService,
        'created_by' => $user->id,
    ]);

    $this->actingAs($user)->get('/transactions/ST-0001')
        ->assertOk()
        ->assertSee('ST-0001')
        ->assertSee('Maria Santos')
        ->assertSee('Appointment')
        ->assertSee('Scheduled for')
        ->assertSee('Hotel Service')
        ->assertSee('Unpaid')
        ->assertSee($user->name)
        ->assertSee('No services have been added yet');
});

test('unknown or malformed transaction ids give a 404', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/transactions/ST-9999')->assertNotFound();
    $this->actingAs($user)->get('/transactions/abc')->assertNotFound();
});

test('the holding page lists recent transactions and has a new transaction button', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/transactions')->assertOk()->assertSee('No transactions yet');

    ServiceTransaction::factory()->create(['primary_customer_name' => 'Maria Santos']);

    $this->actingAs($user)->get('/transactions')
        ->assertSee('ST-0001')
        ->assertSee('Maria Santos')
        ->assertSee(route('transactions.create'), false);
});

test('the sidebar link to transactions is active', function () {
    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')
        ->assertSee(route('transactions.index'), false);
});

test('the creator can discard an empty transaction', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);

    Livewire::actingAs($user)->test(Discard::class, ['transaction' => $transaction])
        ->call('discard')
        ->assertRedirect(route('transactions.index'));

    expect(ServiceTransaction::count())->toBe(0)
        ->and(session('status'))->toContain('discarded');
});

test('an admin can discard any empty transaction', function () {
    $creator = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $creator->id]);

    Livewire::actingAs($admin)->test(Discard::class, ['transaction' => $transaction])->call('discard');

    expect(ServiceTransaction::count())->toBe(0);
});

test('another front desk user cannot discard someone elses transaction', function () {
    $creator = User::factory()->frontDesk()->create();
    $other = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $creator->id]);

    Livewire::actingAs($other)->test(Discard::class, ['transaction' => $transaction])
        ->call('discard')
        ->assertForbidden();

    expect(ServiceTransaction::count())->toBe(1);
});

test('a transaction with services cannot be discarded', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id]);

    Livewire::actingAs($user)->test(Discard::class, ['transaction' => $transaction])
        ->call('discard')
        ->assertRedirect(route('transactions.show', $transaction));

    expect(ServiceTransaction::count())->toBe(1)
        ->and(TransactionDetail::count())->toBe(1)
        ->and(session('error'))->toContain('cannot be discarded');
});

test('the discard button shows only for empty transactions the user may discard', function () {
    $creator = User::factory()->frontDesk()->create();
    $other = User::factory()->frontDesk()->create();
    $admin = User::factory()->admin()->create();
    $transaction = ServiceTransaction::factory()->create(['created_by' => $creator->id]);

    $this->actingAs($creator)->get('/transactions/ST-0001')->assertSee('Discard transaction');
    $this->actingAs($admin)->get('/transactions/ST-0001')->assertSee('Discard transaction');
    $this->actingAs($other)->get('/transactions/ST-0001')->assertDontSee('Discard transaction');

    TransactionDetail::factory()->create(['service_transaction_id' => $transaction->id]);

    $this->actingAs($creator)->get('/transactions/ST-0001')->assertDontSee('Discard transaction');
});

test('the cleanup command removes only old empty unpaid transactions', function () {
    $oldEmpty = ServiceTransaction::factory()->create(['created_at' => now()->subDays(2)]);
    $recentEmpty = ServiceTransaction::factory()->create(['created_at' => now()->subHour()]);
    $oldWithServices = ServiceTransaction::factory()->create(['created_at' => now()->subDays(2)]);
    TransactionDetail::factory()->create(['service_transaction_id' => $oldWithServices->id]);
    $oldPaid = ServiceTransaction::factory()->paid()->create(['created_at' => now()->subDays(2)]);

    $this->artisan('transactions:prune-empty')->assertSuccessful();

    expect(ServiceTransaction::find($oldEmpty->id))->toBeNull()
        ->and(ServiceTransaction::find($recentEmpty->id))->not->toBeNull()
        ->and(ServiceTransaction::find($oldWithServices->id))->not->toBeNull()
        ->and(ServiceTransaction::find($oldPaid->id))->not->toBeNull();
});

test('the cleanup command can use a custom number of hours', function () {
    $empty = ServiceTransaction::factory()->create(['created_at' => now()->subHours(3)]);

    $this->artisan('transactions:prune-empty --hours=2')->assertSuccessful();

    expect(ServiceTransaction::find($empty->id))->toBeNull();
});