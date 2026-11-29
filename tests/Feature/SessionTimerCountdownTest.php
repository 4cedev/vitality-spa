<?php

use App\Enums\ServiceStatus;
use App\Livewire\SessionTimer\Index as CountdownBoard;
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

// A session already running: started at $startedAt with a saved duration in minutes.
function runningSession(string $customer, string $serviceName, ?int $duration, Carbon $startedAt): TransactionDetail
{
    $transaction = ServiceTransaction::factory()->create(['primary_customer_name' => $customer]);

    return TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => $serviceName])->id,
        'assigned_employee_id' => Employee::factory()->create(['full_name' => 'Maria Santos'])->id,
        'duration' => $duration,
        'service_status' => ServiceStatus::InProgress,
        'started_at' => $startedAt,
    ]);
}

// An unsaved detail, for checking the display text on its own.
function timedDetail(?int $minutes, Carbon $startedAt): TransactionDetail
{
    return (new TransactionDetail)->forceFill([
        'service_status' => ServiceStatus::InProgress,
        'duration' => $minutes,
        'started_at' => $startedAt,
    ]);
}

test('the countdown text and tone follow the remaining time', function () {
    $start = Carbon::parse('2026-11-30 10:00:00');
    $detail = timedDetail(60, $start);

    $at = fn (int $secondsAfterStart) => SessionClock::describe($detail, $start->copy()->addSeconds($secondsAfterStart));

    expect($at(0))->toBe(['text' => '60:00 left', 'tone' => 'normal'])
        ->and($at(1200))->toBe(['text' => '40:00 left', 'tone' => 'normal'])
        ->and($at(3299))->toBe(['text' => '05:01 left', 'tone' => 'normal'])
        ->and($at(3300))->toBe(['text' => '05:00 left', 'tone' => 'warn'])
        ->and($at(3599))->toBe(['text' => '00:01 left', 'tone' => 'warn'])
        ->and($at(3600))->toBe(['text' => 'Time is up', 'tone' => 'late'])
        ->and($at(3601))->toBe(['text' => 'Overdue by 00:01', 'tone' => 'late'])
        ->and($at(3900))->toBe(['text' => 'Overdue by 05:00', 'tone' => 'late']);
});

test('a session without a duration counts up and is never late', function () {
    $start = Carbon::parse('2026-11-30 10:00:00');
    $detail = timedDetail(null, $start);

    expect(SessionClock::describe($detail, $start->copy()->addSeconds(750)))
        ->toBe(['text' => 'Running 12:30', 'tone' => 'none'])
        ->and(SessionClock::describe($detail, $start->copy()->addHours(5)))
        ->toBe(['text' => 'Running 300:00', 'tone' => 'none']);
});

test('the remaining time is worked out from the saved start time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('Lara Mendoza', 'Swedish Massage', 60, Carbon::parse('2026-11-30 14:00:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)->assertSee('40:00 left');
});

test('a page refresh continues the countdown instead of restarting it', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create();
    $line = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'duration' => 60,
    ]);

    Livewire::actingAs($user)->test(CountdownBoard::class)->call('startService', $line->id);

    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));

    // A brand new page load, as after pressing refresh.
    $this->actingAs($user)->get('/session-timer')
        ->assertOk()
        ->assertSee('40:00 left')
        ->assertSee('Started 2:00 PM')
        ->assertSee('Ends about 3:00 PM')
        ->assertDontSee('60:00 left');
});

test('the page gives the browser the saved end time and the server time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));
    $user = User::factory()->frontDesk()->create();
    $line = runningSession('Lara Mendoza', 'Swedish Massage', 60, Carbon::parse('2026-11-30 14:00:00'));

    $endMs = $line->fresh()->expectedEndAt()->getTimestamp() * 1000;
    $startMs = $line->fresh()->started_at->getTimestamp() * 1000;
    $nowMs = now()->getTimestamp() * 1000;

    $this->actingAs($user)->get('/session-timer')
        ->assertSee("end: {$endMs},", false)
        ->assertSee("start: {$startMs},", false)
        ->assertSee("offset: {$nowMs} - Date.now()", false)
        ->assertSee('wire:ignore', false);
});

test('a session without a duration gives the browser no end time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('Lara Mendoza', 'Consultation', null, Carbon::parse('2026-11-30 14:00:00'));

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('end: null,', false)
        ->assertSee('Running 20:00')
        ->assertSee('No fixed duration');
});

test('each session counts down from its own duration, in minutes past 59', function () {
    $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('Short Customer', 'Manicure', 30, Carbon::parse('2026-11-30 10:00:00'));
    runningSession('Long Customer', 'Long Package', 90, Carbon::parse('2026-11-30 10:00:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertSee('30:00 left')
        ->assertSee('90:00 left');
});

test('every required detail is shown for an active service', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('Lara Mendoza', 'Swedish Massage', 60, Carbon::parse('2026-11-30 14:00:00'));

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Swedish Massage')
        ->assertSee('Maria Santos')
        ->assertSee('Lara Mendoza')
        ->assertSee('Ends about 3:00 PM')
        ->assertSee('40:00 left');
});

test('when the time is up the service stays in progress and is still listed', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    $line = runningSession('Lara Mendoza', 'Swedish Massage', 30, Carbon::parse('2026-11-30 14:00:00'));

    $this->travelTo(Carbon::parse('2026-11-30 14:30:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertSee('Time is up')
        ->assertSee('1 past expected time')
        ->assertSee('1 in progress')
        ->assertViewHas('active', fn ($rows) => $rows->pluck('id')->all() === [$line->id]);

    $this->travelTo(Carbon::parse('2026-11-30 14:45:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertSee('Overdue by 15:00')
        ->assertSee('1 past expected time');

    expect($line->fresh()->service_status)->toBe(ServiceStatus::InProgress)
        ->and($line->fresh()->ended_at)->toBeNull();
});

test('an overdue service can still be marked completed by hand', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    $line = runningSession('Lara Mendoza', 'Swedish Massage', 30, Carbon::parse('2026-11-30 14:00:00'));

    $this->travelTo(Carbon::parse('2026-11-30 14:40:00'));

    Livewire::actingAs($user)
        ->test(ServiceLines::class, ['transaction' => $line->transaction])
        ->call('changeStatus', $line->id, 'completed')
        ->assertSee('was completed.');

    $fresh = $line->fresh();

    expect($fresh->service_status)->toBe(ServiceStatus::Completed)
        ->and($fresh->ended_at->format('H:i'))->toBe('14:40');

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertViewHas('active', fn ($rows) => $rows->isEmpty())
        ->assertDontSee('past expected time');
});

test('only sessions with a countdown count as past their expected time', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('Late Customer', 'Swedish Massage', 30, Carbon::parse('2026-11-30 12:00:00'));
    runningSession('Timeless Customer', 'Consultation', null, Carbon::parse('2026-11-30 08:00:00'));
    runningSession('On Time Customer', 'Facial', 60, Carbon::parse('2026-11-30 13:50:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertSee('3 in progress')
        ->assertSee('1 past expected time');
});

test('the past expected time badge is hidden when nothing is late', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00'));
    $user = User::factory()->frontDesk()->create();
    runningSession('On Time Customer', 'Facial', 60, Carbon::parse('2026-11-30 13:50:00'));

    Livewire::actingAs($user)->test(CountdownBoard::class)->assertDontSee('past expected time');
});

test('the countdown uses the duration saved on the line, not the catalog', function () {
    $this->travelTo(Carbon::parse('2026-11-30 14:20:00'));
    $user = User::factory()->frontDesk()->create();
    $line = runningSession('Lara Mendoza', 'Swedish Massage', 60, Carbon::parse('2026-11-30 14:00:00'));

    $line->service->update(['duration' => 120]);

    Livewire::actingAs($user)->test(CountdownBoard::class)
        ->assertSee('40:00 left')
        ->assertDontSee('120 minutes');
});