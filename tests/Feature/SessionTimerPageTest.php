<?php

use App\Enums\ServiceLocation;
use App\Enums\ServiceStatus;
use App\Livewire\SessionTimer\Index as SessionBoard;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function boardTransaction(string $customer, array $attributes = []): ServiceTransaction
{
    return ServiceTransaction::factory()->create(array_merge(['primary_customer_name' => $customer], $attributes));
}

function boardLine(
    ServiceTransaction $transaction,
    string $serviceName,
    ServiceStatus $status = ServiceStatus::Pending,
    ?Employee $employee = null,
    array $extra = [],
): TransactionDetail {
    return TransactionDetail::factory()->create(array_merge([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => $serviceName])->id,
        'assigned_employee_id' => $employee?->id,
        'service_status' => $status,
        'duration' => 60,
    ], $extra));
}

function board(User $user)
{
    return Livewire::actingAs($user)->test(SessionBoard::class);
}

test('guests are sent to login', function () {
    $this->get('/session-timer')->assertRedirect('/login');
    Livewire::test(SessionBoard::class)->assertForbidden();
});

test('both admin and front desk can open the session timer page', function () {
    foreach ([User::factory()->admin()->create(), User::factory()->frontDesk()->create()] as $user) {
        $this->actingAs($user)->get('/session-timer')
            ->assertOk()
            ->assertSee('Pending services')
            ->assertSee('Active services');
    }
});

test('the sidebar links to the session timer', function () {
    $this->actingAs(User::factory()->frontDesk()->create())
        ->get('/dashboard')
        ->assertSee(route('sessions.index'), false);
});

test('both sections show an empty message when there is nothing to show', function () {
    $user = User::factory()->frontDesk()->create();

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('No pending services')
        ->assertSee('No active services')
        ->assertSee('0 pending')
        ->assertSee('0 in progress');
});

test('a pending service shows every required detail', function () {
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $transaction = boardTransaction('Lara Mendoza', ['service_location' => ServiceLocation::HotelService]);
    boardLine($transaction, 'Swedish Massage', ServiceStatus::Pending, $maria, ['duration' => 90]);

    $this->actingAs($user)->get('/session-timer')
        ->assertOk()
        ->assertSee('ST-0001')
        ->assertSee('Lara Mendoza')
        ->assertSee('Swedish Massage')
        ->assertSee('Maria Santos')
        ->assertSee('90 minutes')
        ->assertSee('Hotel Service')
        ->assertSee('Start Service')
        ->assertSee(route('transactions.show', $transaction), false);
});

test('each service location is shown', function () {
    $user = User::factory()->frontDesk()->create();

    foreach ([ServiceLocation::OnSite, ServiceLocation::HomeService, ServiceLocation::HotelService] as $location) {
        $transaction = boardTransaction("Customer {$location->value}", ['service_location' => $location]);
        boardLine($transaction, 'Facial', ServiceStatus::Pending, Employee::factory()->create());
    }

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('On-Site')
        ->assertSee('Home Service')
        ->assertSee('Hotel Service');
});

test('an unassigned pending service says so', function () {
    $user = User::factory()->frontDesk()->create();
    boardLine(boardTransaction('Lara Mendoza'), 'Swedish Massage');

    $this->actingAs($user)->get('/session-timer')->assertSee('Unassigned');
});

test('a service with no fixed duration says so', function () {
    $user = User::factory()->frontDesk()->create();
    boardLine(boardTransaction('Lara Mendoza'), 'Consultation', ServiceStatus::Pending, null, ['duration' => null]);

    $this->actingAs($user)->get('/session-timer')->assertSee('No fixed duration');
});

test('an appointment shows its scheduled time', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = boardTransaction('Booked Person', ['scheduled_at' => Carbon::parse('2026-12-05 14:30')]);
    boardLine($transaction, 'Swedish Massage');

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Appointment · Dec 5, 2:30 PM');
});

test('only pending services appear in the pending list and only in progress ones in the active list', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = boardTransaction('Lara Mendoza');

    $pending = boardLine($transaction, 'Pending Service', ServiceStatus::Pending, $employee);
    $running = boardLine($transaction, 'Running Service', ServiceStatus::InProgress, $employee, ['started_at' => now()]);
    boardLine($transaction, 'Done Service', ServiceStatus::Completed, $employee, ['started_at' => now()->subHour(), 'ended_at' => now()]);
    boardLine($transaction, 'Cancelled Service', ServiceStatus::Cancelled);

    board($user)
        ->assertViewHas('pending', fn ($rows) => $rows->pluck('id')->all() === [$pending->id])
        ->assertViewHas('active', fn ($rows) => $rows->pluck('id')->all() === [$running->id])
        ->assertSee('Pending Service')
        ->assertSee('Running Service')
        ->assertDontSee('Done Service')
        ->assertDontSee('Cancelled Service');
});

test('pending services of a paid transaction are not listed', function () {
    $user = User::factory()->frontDesk()->create();
    $paid = ServiceTransaction::factory()->paid()->create(['primary_customer_name' => 'Paid Person']);
    boardLine($paid, 'Swedish Massage');

    board($user)
        ->assertViewHas('pending', fn ($rows) => $rows->isEmpty())
        ->assertDontSee('Paid Person');
});

test('the header counts pending and active services', function () {
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = boardTransaction('Lara Mendoza');
    boardLine($transaction, 'First');
    boardLine($transaction, 'Second');
    boardLine($transaction, 'Third', ServiceStatus::InProgress, $employee, ['started_at' => now()]);

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('2 pending')
        ->assertSee('1 in progress');
});

test('pending services are ordered by scheduled or recorded time, earliest first', function () {
    $user = User::factory()->frontDesk()->create();

    $walkIn = boardTransaction('Walk In Person', ['transacted_at' => Carbon::parse('2026-11-30 10:00')]);
    $booked = boardTransaction('Early Booker', ['transacted_at' => Carbon::parse('2026-11-30 08:00'), 'scheduled_at' => Carbon::parse('2026-11-30 09:00')]);
    $later = boardTransaction('Mid Walker', ['transacted_at' => Carbon::parse('2026-11-30 09:30')]);

    boardLine($walkIn, 'Service A');
    boardLine($booked, 'Service B');
    boardLine($later, 'Service C');

    board($user)->assertSeeInOrder(['Early Booker', 'Mid Walker', 'Walk In Person']);
});

test('at most one hundred pending services are listed and the page says so', function () {
    $user = User::factory()->frontDesk()->create();
    $transaction = boardTransaction('Big Group');
    $service = Service::factory()->create();

    TransactionDetail::factory()->count(101)->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
    ]);

    board($user)
        ->assertViewHas('pending', fn ($rows) => $rows->count() === 100)
        ->assertViewHas('pendingTotal', 101)
        ->assertSee('Showing the first 100 of 101 pending services.')
        ->assertSee('101 pending');
});

test('an active service shows the employee, expected duration, end time and remaining time', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $transaction = boardTransaction('Lara Mendoza');
    boardLine($transaction, 'Swedish Massage', ServiceStatus::InProgress, $maria, ['started_at' => now(), 'duration' => 60]);

    $this->travelTo(now()->setTime(10, 30, 0));

    $this->actingAs($user)->get('/session-timer')
        ->assertOk()
        ->assertSee('ST-0001')
        ->assertSee('Lara Mendoza')
        ->assertSee('Swedish Massage')
        ->assertSee('Maria Santos')
        ->assertSee('60 minutes')
        ->assertSee('Ends about 11:00 AM')
        ->assertSee('Started 10:00 AM')
        ->assertSee('30:00 left');
});

test('the remaining time turns into overdue once the time is up', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    boardLine(boardTransaction('Lara Mendoza'), 'Swedish Massage', ServiceStatus::InProgress, $employee, ['started_at' => now(), 'duration' => 30]);

    $this->travelTo(now()->setTime(10, 35, 0));

    board($user)
        ->assertSee('Overdue by 05:00')
        ->assertDontSee('05:00 left');
});

test('a session with no fixed duration shows the elapsed time instead', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    boardLine(boardTransaction('Lara Mendoza'), 'Consultation', ServiceStatus::InProgress, $employee, ['started_at' => now(), 'duration' => null]);

    $this->travelTo(now()->setTime(10, 12, 30));

    board($user)->assertSee('No fixed duration')->assertSee('Running 12:30');
});

test('the time is formatted as minutes and seconds', function () {
    expect(\App\Support\SessionClock::clock(0))->toBe('00:00')
        ->and(\App\Support\SessionClock::clock(59))->toBe('00:59')
        ->and(\App\Support\SessionClock::clock(3600))->toBe('60:00')
        ->and(\App\Support\SessionClock::clock(3725))->toBe('62:05')
        ->and(\App\Support\SessionClock::clock(-300))->toBe('05:00');
});

test('active services are ordered by whichever finishes soonest', function () {
    $this->travelTo(now()->setTime(10, 0, 0));
    $user = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();
    $transaction = boardTransaction('Lara Mendoza');

    boardLine($transaction, 'Ends At Eleven', ServiceStatus::InProgress, $employee, ['started_at' => Carbon::parse('2026-11-30 10:00'), 'duration' => 60]);
    boardLine($transaction, 'Ends At Ten Forty', ServiceStatus::InProgress, $employee, ['started_at' => Carbon::parse('2026-11-30 10:10'), 'duration' => 30]);
    boardLine($transaction, 'No Duration Session', ServiceStatus::InProgress, $employee, ['started_at' => Carbon::parse('2026-11-30 09:00'), 'duration' => null]);

    $this->travelTo(Carbon::parse('2026-11-30 10:20'));

    board($user)->assertSeeInOrder(['Ends At Ten Forty', 'Ends At Eleven', 'No Duration Session']);
});

test('html in customer names is escaped', function () {
    $user = User::factory()->frontDesk()->create();
    boardLine(boardTransaction('<script>alert(1)</script>'), 'Swedish Massage');

    $this->actingAs($user)->get('/session-timer')->assertDontSee('<script>alert(1)</script>', false);
});

test('pending services show a start button, and say when an employee is missing', function () {
    $user = User::factory()->frontDesk()->create();
    boardLine(boardTransaction('Assigned Person'), 'Swedish Massage', ServiceStatus::Pending, Employee::factory()->create());

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Start Service')
        ->assertDontSee('Assign an employee first');

    boardLine(boardTransaction('Unassigned Person'), 'Foot Spa');

    $this->actingAs($user)->get('/session-timer')
        ->assertSee('Assign an employee first');
});