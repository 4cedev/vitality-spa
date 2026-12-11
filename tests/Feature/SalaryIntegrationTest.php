<?php

use App\Enums\PaymentStatus;
use App\Livewire\Employees\Index as FlowEmployees;
use App\Livewire\Salaries\Create as FlowPrepare;
use App\Livewire\Salaries\Edit as FlowEdit;
use App\Livewire\Salaries\Index as FlowSalaryList;
use App\Livewire\Salaries\Payment as FlowPayment;
use App\Livewire\Transactions\Payment as FlowTransactionPayment;
use App\Livewire\Transactions\ServiceLines as FlowServiceLines;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\SalaryCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Runs one customer visit through the real screens: services added, an employee assigned,
// each service started and completed, the discount set, and the transaction paid.
function flowVisit(User $user, Employee $employee, array $prices, string $paidAt, array $discounts = []): ServiceTransaction
{
    $transaction = ServiceTransaction::factory()->create(['created_by' => $user->id]);
    $lines = Livewire::actingAs($user)->test(FlowServiceLines::class, ['transaction' => $transaction]);

    foreach ($prices as $index => $price) {
        $service = Service::factory()->create(['price' => $price, 'duration' => 60]);
        $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');

        $detail = $transaction->details()->orderBy('id')->get()->last();

        $lines->call('assignEmployee', $detail->id, (string) $employee->id);

        if (isset($discounts[$index])) {
            $lines->call('setDiscount', $detail->id, (string) $discounts[$index]);
        }

        $lines->call('changeStatus', $detail->id, 'in_progress');
        $lines->call('changeStatus', $detail->id, 'completed');
    }

    test()->travelTo(Carbon::parse($paidAt));

    $transaction = $transaction->fresh();

    Livewire::actingAs($user)->test(FlowTransactionPayment::class, ['transaction' => $transaction])
        ->call('markPaid', $transaction->net_amount)
        ->assertHasNoErrors();

    return $transaction->fresh();
}

test('the whole salary workflow works with employees and transactions', function () {
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00'));

    $admin = User::factory()->admin()->create(['name' => 'Owner']);
    $desk = User::factory()->frontDesk()->create();
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);

    // 1. Customers are served and pay at the front desk (the worked example from the plan).
    $first = flowVisit($desk, $maria, [500], '2026-11-05 10:00', [0 => 50]);   // net 450
    $second = flowVisit($desk, $maria, [350, 250], '2026-11-10 11:00');         // net 350 and 250
    $third = flowVisit($desk, $ana, [1000], '2026-11-12 14:00');                // net 1,000
    $unpaidWork = flowVisit($desk, $maria, [400], '2026-11-20 09:00');         // paid in November

    // A transaction that is only completed, not paid, in the same period.
    $this->travelTo(Carbon::parse('2026-11-21 09:00:00'));
    $unpaid = ServiceTransaction::factory()->create(['created_by' => $desk->id]);
    $lines = Livewire::actingAs($desk)->test(FlowServiceLines::class, ['transaction' => $unpaid]);
    $service = Service::factory()->create(['price' => 9999, 'duration' => 60]);
    $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');
    $detail = $unpaid->details()->first();
    $lines->call('assignEmployee', $detail->id, (string) $maria->id)->call('changeStatus', $detail->id, 'in_progress')->call('changeStatus', $detail->id, 'completed');

    // A payment made in December must not appear in November's salary.
    $december = flowVisit($desk, $maria, [800], '2026-12-02 10:00');

    // 2. Back at the end of the period's aftermath, the owner prepares Maria's November salary.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));

    $form = Livewire::actingAs($admin)->test(FlowPrepare::class)
        ->set('employee_id', (string) $maria->id)
        ->set('pay_period_start', '2026-11-01')
        ->set('pay_period_end', '2026-11-30')
        ->set('basic_salary', '5000')
        ->set('deductions', '200')
        ->set('daily_allowance', '150')
        ->set('allowance_days', '10');

    // Commission: 30% of (450 + 350 + 250 + 400) = 435.00, from 4 services, not the unpaid one or December's.
    $form->assertSee('Commission (4 services, 30% of net)')
        ->assertSee('₱435.00')
        ->assertSee('1 completed service for this employee is waiting for payment')
        ->call('save')
        ->assertHasNoErrors();

    $salary = SalaryRecord::first();

    expect($salary->salary_id)->toBe('SAL-0001')
        ->and($salary->total_commission)->toBe('435.00')
        ->and($salary->allowance)->toBe('1500.00')
        ->and($salary->net_salary)->toBe('6735.00')   // 5,000 + 435 + 1,500 - 200
        ->and($salary->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($salary->prepared_by)->toBe($admin->id);

    // 3. The saved commission is exactly what the paid transactions say.
    $reference = (int) round((float) DB::table('transaction_details')
        ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
        ->where('transaction_details.assigned_employee_id', $maria->id)
        ->where('transaction_details.service_status', 'completed')
        ->where('service_transactions.payment_status', 'paid')
        ->whereBetween('service_transactions.paid_at', ['2026-11-01 00:00:00', '2026-11-30 23:59:59'])
        ->sum('transaction_details.commission') * 100);

    expect($reference)->toBe(43500)
        ->and(SalaryCalculator::calculate($maria, '2026-11-01', '2026-11-30', 0)->commissionCents)->toBe($reference);

    // 4. Ana's salary is prepared too, and an overlapping one for Maria is refused.
    Livewire::actingAs($admin)->test(FlowPrepare::class)
        ->set('employee_id', (string) $ana->id)->set('pay_period_start', '2026-11-01')->set('pay_period_end', '2026-11-30')
        ->set('basic_salary', '4000')->call('save')->assertHasNoErrors();

    $overlap = Livewire::actingAs($admin)->test(FlowPrepare::class)
        ->set('employee_id', (string) $maria->id)->set('pay_period_start', '2026-11-15')->set('pay_period_end', '2026-12-05')
        ->set('basic_salary', '5000')->call('save');

    expect($overlap->instance()->formError)->toContain('SAL-0001')->toContain('overlaps');

    // 5. The owner corrects Maria's deductions. The net follows, and nothing is duplicated.
    Livewire::actingAs($admin)->test(FlowEdit::class, ['record' => $salary])
        ->set('deductions', '100')->call('save')->assertHasNoErrors();

    expect(SalaryRecord::count())->toBe(2)
        ->and($salary->fresh()->net_salary)->toBe('6835.00');

    // 6. Search and tabs find the records.
    Livewire::actingAs($admin)->test(FlowSalaryList::class)
        ->assertSee('Unpaid (2)')->assertSee('₱11,135.00 still to pay across 2 records')
        ->set('search', 'maria')->assertSee('SAL-0001')->assertDontSee('SAL-0002')->assertSee('₱6,835.00 still to pay across 1 record');

    // 7. Payment: refused if the commission is stale, then recorded at the reviewed figure.
    $december->details()->first()->transaction->forceFill(['paid_at' => Carbon::parse('2026-11-30 18:00')])->save();

    Livewire::actingAs($admin)->test(FlowPayment::class, ['record' => $salary->fresh()])
        ->assertSee('no longer matches the paid transactions')->assertDontSee('Record payment of');

    // The owner refreshes the commission by saving the record, which then can be paid.
    Livewire::actingAs($admin)->test(FlowEdit::class, ['record' => $salary->fresh()])->call('save')->assertHasNoErrors();

    expect($salary->fresh()->total_commission)->toBe('675.00');   // 435 + 30% of 800

    Livewire::actingAs($admin)->test(FlowPayment::class, ['record' => $salary->fresh()])
        ->assertSee('Record payment of ₱7,075.00')
        ->set('payment_date', '2026-12-05')
        ->call('markPaid')
        ->assertHasNoErrors();

    $paid = $salary->fresh();

    expect($paid->payment_status)->toBe(PaymentStatus::Paid)
        ->and($paid->payment_date->format('Y-m-d'))->toBe('2026-12-05')
        ->and($paid->paid_by)->toBe($admin->id)
        ->and($paid->net_salary)->toBe('7075.00');

    // 8. The record is locked for good and moves to the paid tab.
    expect(fn () => $paid->update(['basic_salary' => 1]))->toThrow(DomainException::class);
    expect(fn () => $paid->deleteUnpaid())->toThrow(DomainException::class);

    Livewire::actingAs($admin)->test(FlowSalaryList::class)->set('tab', 'paid')
        ->assertSee('Maria Santos')->assertSee('Dec 5, 2026')->assertSee('₱7,075.00 paid across 1 record');

    // 9. Every screen shows the same record, and Front Desk sees none of it.
    $this->actingAs($admin)->get('/salaries/SAL-0001')
        ->assertOk()->assertSee('Maria Santos')->assertSee('Paid')->assertSee('December 5, 2026')->assertSee('Owner')->assertSee('₱675.00');

    foreach (['/salaries', '/salaries/create', '/salaries/SAL-0001', '/salaries/SAL-0002/edit'] as $url) {
        $this->actingAs($desk)->get($url)->assertForbidden();
    }

    // 10. Employees: the one with an unpaid salary can still be deactivated (history is kept), and still shows on records.
    Livewire::actingAs($admin)->test(FlowEmployees::class)->call('toggleActive', $ana->id);

    expect($ana->fresh()->is_active)->toBeFalse();

    $this->actingAs($admin)->get('/salaries?tab=all')->assertSee('Ana Reyes');

    // 11. The data is consistent from beginning to end.
    $this->artisan('salary:verify')
        ->expectsOutputToContain('The salary records are consistent with the transactions and ready for reporting.')
        ->assertSuccessful();
});

test('the salary commission matches the transaction details after services are discounted and cancelled', function () {
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00'));
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();
    $employee = Employee::factory()->create();

    $transaction = ServiceTransaction::factory()->create(['created_by' => $desk->id]);
    $lines = Livewire::actingAs($desk)->test(FlowServiceLines::class, ['transaction' => $transaction]);

    foreach ([600, 400, 200] as $price) {
        $service = Service::factory()->create(['price' => $price, 'duration' => 60]);
        $lines->set('service_id', (string) $service->id)->set('quantity', '1')->call('addService');
    }

    [$a, $b, $c] = $transaction->details()->orderBy('id')->get()->all();

    foreach ([$a, $b] as $line) {
        $lines->call('assignEmployee', $line->id, (string) $employee->id)
            ->call('changeStatus', $line->id, 'in_progress')->call('changeStatus', $line->id, 'completed');
    }

    $lines->call('setDiscount', $a->id, '100');          // net 500, commission 150
    $lines->call('changeStatus', $c->id, 'cancelled');   // cancelled, no commission

    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    $transaction = $transaction->fresh();
    Livewire::actingAs($desk)->test(FlowTransactionPayment::class, ['transaction' => $transaction])->call('markPaid', $transaction->net_amount);

    $calc = SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', 0);

    // 30% of 500 = 150 and 30% of 400 = 120. The cancelled service earns nothing.
    expect($calc->serviceCount)->toBe(2)
        ->and($calc->commissionCents)->toBe(27000)
        ->and($calc->isConsistent())->toBeTrue()
        ->and($c->fresh()->commission)->toBe('0.00');
});

test('the consistency check passes on an empty table and on healthy data', function () {
    $this->artisan('salary:verify')
        ->expectsOutputToContain('The salary records are consistent with the transactions and ready for reporting.')
        ->assertSuccessful();

    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
    $this->actingAs(User::factory()->admin()->create());

    SalaryRecord::factory()->count(2)->create();
    SalaryRecord::factory()->paid()->forPeriod('2026-10-01', '2026-10-15')->create();
    SalaryRecord::factory()->forPeriod('2026-09-01', '2026-09-15')->create()->deleteUnpaid();

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Every salary ID is in the SAL-0001 format')
        ->expectsOutputToContain('Salary numbers are continuous')
        ->expectsOutputToContain('The salary records are consistent with the transactions and ready for reporting.')
        ->assertSuccessful();
});

test('the consistency check reports a commission that no longer matches the transactions', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
    $employee = Employee::factory()->create();

    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-30')->create(['employee_id' => $employee->id, 'total_commission' => 300]);

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Records whose commission no longer matches the paid transactions: SAL-0001')
        ->assertFailed();
});

test('the consistency check reports a malformed or missing salary number', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));

    SalaryRecord::factory()->create(['salary_id' => 'SAL-0001']);
    SalaryRecord::factory()->forPeriod('2026-10-01', '2026-10-15')->create(['salary_id' => 'SAL-0003']);

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Salary numbers are not continuous: expected SAL-0002 but found SAL-0003')
        ->assertFailed();

    SalaryRecord::query()->update(['salary_id' => DB::raw("CONCAT('SALARY-', id)")]);

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Salary IDs that are not in the SAL-0001 format')
        ->assertFailed();
});

test('the consistency check reports overlapping pay periods and a net that does not add up', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
    $employee = Employee::factory()->create();

    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $employee->id]);
    SalaryRecord::factory()->forPeriod('2026-11-16', '2026-11-30')->create(['employee_id' => $employee->id]);

    // A record forced to overlap, and one with a wrong net, behind the application's back.
    DB::table('salary_records')->where('id', 2)->update(['pay_period_start' => '2026-11-10']);
    DB::table('salary_records')->where('id', 1)->update(['net_salary' => 1]);

    $driver = DB::getDriverName();

    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL refuses the inconsistent net by itself, which is the intended protection.');
    }

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Overlapping pay periods of the same employee: 1')
        ->expectsOutputToContain('Records whose net salary does not add up: 1')
        ->assertFailed();
});

test('the consistency check reports paid records with missing payment details', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));

    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL refuses these rows by itself, which is the intended protection.');
    }

    $record = SalaryRecord::factory()->paid()->create();

    DB::table('salary_records')->where('id', $record->id)->update(['payment_date' => null, 'paid_by' => null]);

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Paid records with no payment date: 1')
        ->expectsOutputToContain('Paid records with no record of who paid: 1')
        ->assertFailed();
});

test('the consistency check reports deleted records that were paid or have no deleter', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
    $user = User::factory()->admin()->create();

    $paid = SalaryRecord::factory()->paid()->create();
    DB::table('salary_records')->where('id', $paid->id)->update(['deleted_at' => now(), 'deleted_by' => $user->id]);

    $unpaid = SalaryRecord::factory()->forPeriod('2026-09-01', '2026-09-15')->create();
    DB::table('salary_records')->where('id', $unpaid->id)->update(['deleted_at' => now(), 'deleted_by' => null]);

    $this->artisan('salary:verify')
        ->expectsOutputToContain('Deleted records that were already paid: 1')
        ->expectsOutputToContain('Deleted records with no record of who deleted them: 1')
        ->assertFailed();
});