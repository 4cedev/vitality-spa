<?php

use App\Enums\ServiceStatus;
use App\Livewire\SessionTimer\Index as CompletionBoard;
use App\Livewire\Transactions\Payment;
use App\Livewire\Transactions\ServiceLines;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\SessionClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// A service already in progress: started at $startedAt with a saved duration in minutes.
function inProgressLine(?int $duration = 60, string $startedAt = '2026-11-30 10:00:00', array $extra = [], array $transaction = []): TransactionDetail
{
    $tx = ServiceTransaction::factory()->create(array_merge(['primary_customer_name' => 'Lara Mendoza'], $transaction));

    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $tx->id,
        'service_id' => Service::factory()->create(['service_name' => 'Swedish Massage'])->id,
        'assigned_employee_id' => Employee::factory()->create()->id,
        'duration' => $duration,
        'service_status' => ServiceStatus::InProgress,
        'started_at' => Carbon::parse($startedAt),
    ], $extra));
}

function completionBoardFor(User $user)
{
    return Livewire::actingAs($user)->test(CompletionBoard::class);
}

test('guests cannot complete services', function () {
    Livewire::test(CompletionBoard::class)->assertForbidden();
});

test('both admin and front desk can complete a service', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $line = inProgressLine(startedAt: now()->subMinutes(30)->toDateTimeString());

        completionBoardFor($user)->call('completeService', $line->id)->assertHasNoErrors();

        expect($line->fresh()->service_status)->toBe(ServiceStatus::Completed);
    }
});

test('completing records the actual end time and keeps the start time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:52:30'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine();

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('Swedish Massage was completed.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Completed)
        ->and($fresh->started_at->format('H:i:s'))->toBe('10:00:00')
        ->and($fresh->ended_at->format('H:i:s'))->toBe('10:52:30');
});

test('finishing early records the real time, not the expected end', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:20:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(duration: 60);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('Took 20 minutes. 40 minutes earlier than planned.');

    expect($line->fresh()->ended_at->format('H:i'))->toBe('10:20');
});

test('finishing late records the real time, not the expected end', function () {
    $this->travelTo(Carbon::parse('2026-11-30 11:15:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(duration: 60);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('Took 75 minutes. 15 minutes later than planned.');

    expect($line->fresh()->ended_at->format('H:i'))->toBe('11:15');
});

test('finishing within a minute of the plan counts as on time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:59:40'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(duration: 60);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('Right on the planned 60 minutes.');
});

test('a service with no fixed duration says how long it took and nothing about the plan', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:07:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(duration: null);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('Took 7 minutes.')
        ->assertDontSee('planned');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Completed);
});

test('the timing note wording', function () {
    $start = Carbon::parse('2026-11-30 10:00:00');
    $note = fn (?int $planned, int $seconds) => SessionClock::completionNote(
        (new TransactionDetail)->forceFill([
            'duration' => $planned,
            'started_at' => $start,
            'ended_at' => $start->copy()->addSeconds($seconds),
        ])
    );

    expect($note(60, 3600))->toBe('Took 60 minutes. Right on the planned 60 minutes.')
        ->and($note(60, 3659))->toBe('Took 61 minutes. Right on the planned 60 minutes.')
        ->and($note(60, 3720))->toBe('Took 62 minutes. 2 minutes later than planned.')
        ->and($note(60, 3540))->toBe('Took 59 minutes. 1 minute earlier than planned.')
        ->and($note(60, 60))->toBe('Took 1 minute. 59 minutes earlier than planned.')
        ->and($note(null, 420))->toBe('Took 7 minutes.')
        ->and(SessionClock::completionNote(new TransactionDetail))->toBe('');
});

test('a completed service leaves the active list and the counts update', function () {
    $user = User::factory()->frontDesk()->create();
    $first = inProgressLine(startedAt: now()->subMinutes(10)->toDateTimeString());
    $second = inProgressLine(startedAt: now()->subMinutes(5)->toDateTimeString());

    completionBoardFor($user)
        ->assertViewHas('active', fn ($rows) => $rows->count() === 2)
        ->assertSee('2 in progress')
        ->call('completeService', $first->id)
        ->assertViewHas('active', fn ($rows) => $rows->pluck('id')->all() === [$second->id])
        ->assertSee('1 in progress');
});

test('completing one service leaves the others untouched', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = ServiceTransaction::factory()->create();
    $employee = Employee::factory()->create();

    $make = fn () => TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_status' => ServiceStatus::InProgress,
        'started_at' => now()->subMinutes(10),
    ]);

    [$first, $second] = [$make(), $make()];

    completionBoardFor($user)->call('completeService', $first->id);

    expect($first->fresh()->service_status)->toBe(ServiceStatus::Completed)
        ->and($second->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($second->fresh()->ended_at)->toBeNull();
});

test('an overdue service can still be completed from the session timer', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:45:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(duration: 30);

    completionBoardFor($user)
        ->assertSee('Overdue by 15:00')
        ->call('completeService', $line->id)
        ->assertDontSee('Overdue by')
        ->assertDontSee('past expected time');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Completed);
});

test('a pending service cannot be completed', function () {
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(extra: ['service_status' => ServiceStatus::Pending, 'started_at' => null]);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('cannot be changed to completed');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Pending)
        ->and($line->fresh()->ended_at)->toBeNull();
});

test('a service that is already completed cannot be completed again', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:30:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine();
    $page = completionBoardFor($user);

    $page->call('completeService', $line->id)->assertSee('was completed.');
    $firstEnd = $line->fresh()->ended_at;

    $this->travel(15)->minutes();

    $page->call('completeService', $line->id)->assertSee('cannot be changed to completed');

    expect($line->fresh()->ended_at->equalTo($firstEnd))->toBeTrue();
});

test('a cancelled service cannot be completed', function () {
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(extra: ['service_status' => ServiceStatus::Cancelled]);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('cannot be changed to completed');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::Cancelled)
        ->and($line->fresh()->ended_at)->toBeNull();
});

test('a service in a paid transaction cannot be completed', function () {
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(transaction: ['payment_status' => 'paid', 'paid_at' => now()]);

    completionBoardFor($user)
        ->call('completeService', $line->id)
        ->assertSee('This transaction is already paid');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress);
});

test('a service that no longer exists gives a clear message', function () {
    $user = User::factory()->frontDesk()->create();

    completionBoardFor($user)->call('completeService', 99999)->assertSee('That service entry no longer exists.');
});

test('completing does not change any amounts', function () {
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(extra: ['service_price' => 500, 'discount_amount' => 50]);
    $line->transaction->recalculate();

    completionBoardFor($user)->call('completeService', $line->id);

    expect($line->fresh()->net_amount)->toBe('450.00')
        ->and($line->fresh()->commission)->toBe('135.00')
        ->and($line->transaction->fresh()->net_amount)->toBe('450.00');
});

test('the completed status and times show on the related transaction', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:52:00'));
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(extra: [], transaction: ['created_by' => User::factory()->frontDesk()->create()->id]);

    completionBoardFor($user)->call('completeService', $line->id);

    $this->actingAs($user)->get('/transactions/'.$line->transaction->transaction_id)
        ->assertOk()
        ->assertSee('Completed')
        ->assertSee('10:00 AM')
        ->assertSee('10:52 AM')
        ->assertSee('52 min')
        ->assertSee('1 completed')
        ->assertDontSee('Cancel service');
});

test('completing the last service makes the transaction ready for payment', function () {
    $user = User::factory()->frontDesk()->create();
    $line = inProgressLine(startedAt: now()->subMinutes(30)->toDateTimeString());
    $transaction = $line->transaction;
    $transaction->recalculate();

    expect($transaction->fresh()->paymentBlocker())->toContain('still pending or in progress');

    completionBoardFor($user)->call('completeService', $line->id);

    expect($transaction->fresh()->paymentBlocker())->toBeNull();

    Livewire::actingAs($user)->test(Payment::class, ['transaction' => $transaction->fresh()])
        ->assertSee('Record payment of');
});

test('the session timer and the transaction page complete a service in the same way', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:30:00'));
    $user = User::factory()->frontDesk()->create();
    $fromTimer = inProgressLine();
    $fromTransaction = inProgressLine();

    completionBoardFor($user)->call('completeService', $fromTimer->id);

    Livewire::actingAs($user)
        ->test(ServiceLines::class, ['transaction' => $fromTransaction->transaction])
        ->call('changeStatus', $fromTransaction->id, 'completed');

    foreach ([$fromTimer, $fromTransaction] as $line) {
        expect($line->fresh()->service_status)->toBe(ServiceStatus::Completed)
            ->and($line->fresh()->ended_at->format('H:i'))->toBe('10:30');
    }
});

test('active rows have a complete button with a confirmation, and pending rows do not', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/session-timer')->assertDontSee('Complete Service');

    inProgressLine(startedAt: now()->subMinutes(10)->toDateTimeString());

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Complete Service')
        ->assertSee('Mark Swedish Massage for Lara Mendoza as completed?')
        ->assertSee('The end time will be recorded now.');

    TransactionDetail::query()->update(['service_status' => ServiceStatus::Completed->value, 'ended_at' => now()]);

    $this->actingAs($user)->get('/session-timer')->assertDontSee('Complete Service');
});