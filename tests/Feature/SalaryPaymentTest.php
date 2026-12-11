<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Livewire\Salaries\Edit as SlpEditPage;
use App\Livewire\Salaries\Index as SlpTabs;
use App\Livewire\Salaries\Payment as SlpPanel;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\SalaryCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

// An unpaid November record with no services, so its commission is 0 and consistent.
function slpRecord(?Employee $employee = null, array $attributes = []): SalaryRecord
{
    $employee ??= Employee::factory()->create(['full_name' => 'Maria Santos']);

    return SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-30')->create(array_merge([
        'employee_id' => $employee->id,
        'basic_salary' => 5000,
    ], $attributes));
}

// A completed service in a transaction paid at $paidAt, with amounts calculated as the app does.
function slpLine(Employee $employee, string $paidAt, float|int|string $price): TransactionDetail
{
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse($paidAt)]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => $price,
        'discount_amount' => 0,
        'service_status' => ServiceStatus::Completed,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function slpPanel(User $user, SalaryRecord $record)
{
    return Livewire::actingAs($user)->test(SlpPanel::class, ['record' => $record]);
}

function slpError($component, string $field): ?string
{
    return $component->instance()->getErrorBag()->first($field) ?: null;
}

function slpVersion(SalaryRecord $record): string
{
    return $record->fresh()->updated_at->format('Y-m-d H:i:s');
}

test('guests and front desk cannot use the payment panel', function () {
    $record = slpRecord();

    Livewire::test(SlpPanel::class, ['record' => $record])->assertForbidden();
    Livewire::actingAs(User::factory()->frontDesk()->create())->test(SlpPanel::class, ['record' => $record])->assertForbidden();

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('the payment panel cannot receive amounts, status or users from the browser', function () {
    foreach (['payment_status', 'paid_by', 'net_salary', 'net', 'amount', 'salary_id'] as $property) {
        expect(property_exists(SlpPanel::class, $property))->toBeFalse();
    }
});

test('the admin can record a payment with the date, status and who paid', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    slpPanel($admin, $record)
        ->assertSet('payment_date', '2026-12-06')
        ->set('payment_date', '2026-12-05')
        ->call('markPaid')
        ->assertHasNoErrors()
        ->assertRedirect(route('salaries.show', $record));

    $fresh = $record->fresh();

    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->isPaid())->toBeTrue()
        ->and($fresh->payment_date->format('Y-m-d'))->toBe('2026-12-05')
        ->and($fresh->paid_by)->toBe($admin->id)
        ->and($fresh->payer->is($admin))->toBeTrue()
        ->and(session('status'))->toBe('Salary SAL-0001 for Maria Santos was marked as paid on December 5, 2026. Net salary: ₱5,000.00.');
});

test('the payment date defaults to today', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    slpPanel($admin, $record)->call('markPaid')->assertHasNoErrors();

    expect($record->fresh()->payment_date->format('Y-m-d'))->toBe('2026-12-06');
});

test('paying changes nothing but the payment fields', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord(null, ['allowance' => 1000, 'deductions' => 200, 'notes' => 'Late twice']);
    $before = $record->fresh();

    slpPanel($admin, $record)->call('markPaid')->assertHasNoErrors();

    $after = $record->fresh();

    expect($after->basic_salary)->toBe($before->basic_salary)
        ->and($after->total_commission)->toBe($before->total_commission)
        ->and($after->allowance)->toBe('1000.00')
        ->and($after->deductions)->toBe('200.00')
        ->and($after->net_salary)->toBe('5800.00')
        ->and($after->notes)->toBe('Late twice')
        ->and($after->employee_id)->toBe($before->employee_id)
        ->and($after->pay_period_start->format('Y-m-d'))->toBe('2026-11-01')
        ->and($after->pay_period_end->format('Y-m-d'))->toBe('2026-11-30')
        ->and($after->prepared_by)->toBe($before->prepared_by)
        ->and($after->salary_id)->toBe('SAL-0001');
});

test('the payment date is required, real, not in the future and not before the pay period starts', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    foreach (['', 'not a date', '2026-02-31'] as $bad) {
        slpPanel($admin, $record)->set('payment_date', $bad)->call('markPaid')->assertHasErrors(['payment_date']);
    }

    $future = slpPanel($admin, $record)->set('payment_date', '2026-12-07')->call('markPaid')->assertHasErrors(['payment_date']);
    expect(slpError($future, 'payment_date'))->toBe('The payment date cannot be in the future.');

    $early = slpPanel($admin, $record)->set('payment_date', '2026-10-31')->call('markPaid')->assertHasErrors(['payment_date']);
    expect(slpError($early, 'payment_date'))->toBe('The payment date cannot be before the pay period starts.');

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($record->fresh()->payment_date)->toBeNull();

    // The first day of the period and today are both fine.
    slpPanel($admin, $record)->set('payment_date', '2026-11-01')->call('markPaid')->assertHasNoErrors();

    expect($record->fresh()->payment_date->format('Y-m-d'))->toBe('2026-11-01');
});

test('a paid record cannot be paid again', function () {
    $admin = User::factory()->admin()->create();
    $other = User::factory()->admin()->create();
    $record = slpRecord();

    slpPanel($admin, $record)->set('payment_date', '2026-12-04')->call('markPaid');

    $paid = $record->fresh();

    expect(fn () => $paid->recordPayment($other, '2026-12-05', $paid->net_salary, slpVersion($paid)))
        ->toThrow(DomainException::class, 'This salary record is already paid.');

    $after = $record->fresh();

    expect($after->paid_by)->toBe($admin->id)
        ->and($after->payment_date->format('Y-m-d'))->toBe('2026-12-04');
});

test('a record that was paid while the panel was open is shown as it now is', function () {
    $admin = User::factory()->admin()->create();
    $other = User::factory()->admin()->create();
    $record = slpRecord();

    $panel = slpPanel($admin, $record);

    SalaryRecord::find($record->id)->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-03', 'paid_by' => $other->id])->save();

    $panel->call('markPaid')->assertRedirect(route('salaries.show', $record));

    expect(session('error'))->toBe('This salary record is already paid.')
        ->and($record->fresh()->paid_by)->toBe($other->id)
        ->and($record->fresh()->payment_date->format('Y-m-d'))->toBe('2026-12-03');
});

test('payment is refused if the record was edited after the panel was opened', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    $panel = slpPanel($admin, $record);

    DB::table('salary_records')->where('id', $record->id)->update(['notes' => 'Changed elsewhere', 'updated_at' => now()->addMinutes(5)]);

    $panel->call('markPaid')->assertSee('changed after you opened it');

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('payment is refused if the net salary changed after the panel was opened', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    $panel = slpPanel($admin, $record);

    // Same last-updated time, but the amounts are different.
    DB::table('salary_records')->where('id', $record->id)->update(['basic_salary' => 6000, 'net_salary' => 6000]);

    $panel->call('markPaid')->assertSee('changed after you opened it');

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('payment is refused when the saved commission no longer matches the paid transactions', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    slpLine($employee, '2026-11-05 10:00', 500);
    $record = SalaryRecord::factory()->create(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', 5000)->toRecordAttributes());

    expect($record->total_commission)->toBe('150.00');

    // Another paid service is found in the period after the record was prepared.
    slpLine($employee, '2026-11-25 10:00', 1000);

    $panel = slpPanel($admin, $record)
        ->assertSee('no longer matches the paid transactions')
        ->assertDontSee('Record payment of');

    $panel->call('markPaid')->assertSee('no longer matches the paid transactions');

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);

    // Refreshing the commission (what Edit does when saving) makes payment possible.
    $record->forceFill(['total_commission' => '450.00'])->save();

    slpPanel($admin, $record->fresh())
        ->assertSee('Record payment of ₱5,450.00')
        ->call('markPaid')
        ->assertHasNoErrors();

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('payment is refused when a commission breaks the 30 percent rule', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $line = slpLine($employee, '2026-11-05 10:00', 500);
    $record = SalaryRecord::factory()->create(SalaryCalculator::calculate($employee, '2026-11-01', '2026-11-30', 5000)->toRecordAttributes());

    DB::table('transaction_details')->where('id', $line->id)->update(['commission' => 999]);

    slpPanel($admin, $record)->assertSee('do not match the 30% rule')->call('markPaid')->assertSee('do not match the 30% rule');

    expect($record->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

test('a record deleted while the panel was open sends you back to the list', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $record = slpRecord();

    $panel = slpPanel($admin, $record);

    SalaryRecord::find($record->id)->deleteUnpaid();

    $panel->call('markPaid')->assertRedirect(route('salaries.index'));

    expect(session('status'))->toBe('That salary record no longer exists.');
});

test('payment locks the record for good', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    slpPanel($admin, $record)->call('markPaid');

    $paid = $record->fresh();

    expect(fn () => $paid->update(['basic_salary' => 9999]))->toThrow(DomainException::class, 'A paid salary record cannot be changed.');
    expect(fn () => $paid->forceFill(['payment_status' => 'unpaid'])->save())->toThrow(DomainException::class, 'cannot be set back to unpaid');
    expect(fn () => $paid->deleteUnpaid())->toThrow(DomainException::class, 'A paid salary record cannot be deleted.');

    Livewire::actingAs($admin)->test(SlpEditPage::class, ['record' => $paid])->assertSee('has been paid, so it can no longer be changed');

    $this->actingAs($admin)->get(route('salaries.edit', $paid))->assertRedirect(route('salaries.show', $paid));

    expect($record->fresh()->basic_salary)->toBe('5000.00');
});

test('an unpaid record can be edited and then paid at the edited figure', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    Livewire::actingAs($admin)->test(SlpEditPage::class, ['record' => $record])
        ->set('basic_salary', '6000')->call('save')->assertHasNoErrors();

    slpPanel($admin, $record->fresh())->assertSee('Record payment of ₱6,000.00')->call('markPaid')->assertHasNoErrors();

    expect($record->fresh()->net_salary)->toBe('6000.00')
        ->and($record->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('the details page shows the payment panel with the amount and a record payment button', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertOk()
        ->assertSee('Payment')
        ->assertSee('Amount to pay')
        ->assertSee('₱5,000.00')
        ->assertSee('Unpaid')
        ->assertSee('Payment date')
        ->assertSee('Record payment of ₱5,000.00')
        ->assertSee('Record payment of ₱5,000.00 to Maria Santos for Nov 1, 2026 to Nov 30, 2026? This cannot be undone.');
});

test('the details page shows who recorded the payment and hides the button once paid', function () {
    $admin = User::factory()->admin()->create();
    $payer = User::factory()->admin()->create(['name' => 'Payer Person']);
    $record = SalaryRecord::factory()->paid()->create(['paid_by' => $payer->id, 'basic_salary' => 5000]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertOk()
        ->assertSee('Amount paid')
        ->assertSee('Salary paid.')
        ->assertSee('December 6, 2026')
        ->assertSee('recorded by Payer Person')
        ->assertSee('Payment recorded by')
        ->assertDontSee('Record payment of')
        ->assertDontSee('Amount to pay');
});

test('the details page explains what blocks a payment instead of showing the button', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $record = SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-30')->create(['employee_id' => $employee->id, 'total_commission' => 300]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('no longer matches the paid transactions')
        ->assertDontSee('Record payment of');
});

test('front desk cannot reach a salary details page at all', function () {
    $record = slpRecord();

    $this->actingAs(User::factory()->frontDesk()->create())->get(route('salaries.show', $record))->assertForbidden();
});

function slpMixedRecords(): void
{
    $named = fn (string $name) => Employee::factory()->create(['full_name' => $name])->id;

    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $named('Unpaid Person'), 'basic_salary' => 5000]);
    SalaryRecord::factory()->forPeriod('2026-11-16', '2026-11-30')->create(['employee_id' => $named('Second Unpaid Person'), 'basic_salary' => 5500]);
    SalaryRecord::factory()->paid()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $named('Settled Person'), 'basic_salary' => 4000]);
}

test('the list opens on the unpaid tab and shows only unpaid records', function () {
    $admin = User::factory()->admin()->create();
    slpMixedRecords();

    Livewire::actingAs($admin)->test(SlpTabs::class)
        ->assertSet('tab', 'unpaid')
        ->assertSee('Unpaid Person')
        ->assertSee('Second Unpaid Person')
        ->assertDontSee('Settled Person');
});

test('the paid tab shows only paid records and the all tab shows both', function () {
    $admin = User::factory()->admin()->create();
    slpMixedRecords();

    Livewire::actingAs($admin)->test(SlpTabs::class)->set('tab', 'paid')
        ->assertSee('Settled Person')
        ->assertDontSee('Unpaid Person');

    Livewire::actingAs($admin)->test(SlpTabs::class)->set('tab', 'all')
        ->assertSee('Settled Person')
        ->assertSee('Unpaid Person')
        ->assertSee('Second Unpaid Person');

    $this->actingAs($admin)->get('/salaries?tab=all')->assertSee('Settled Person')->assertSee('Unpaid Person');
});

test('the tabs show how many records are in each group and the amounts', function () {
    $admin = User::factory()->admin()->create();
    slpMixedRecords();

    Livewire::actingAs($admin)->test(SlpTabs::class)
        ->assertSee('Unpaid (2)')
        ->assertSee('Paid (1)')
        ->assertSee('All (3)')
        ->assertSee('3 salary records')
        ->assertSee('₱10,500.00 still to pay across 2 records')
        ->set('tab', 'paid')
        ->assertSee('₱4,000.00 paid across 1 record')
        ->set('tab', 'all')
        ->assertSee('₱14,500.00 net salary across 3 records');
});

test('an unknown tab falls back to the unpaid tab', function () {
    $admin = User::factory()->admin()->create();
    slpMixedRecords();

    Livewire::actingAs($admin)->test(SlpTabs::class)->set('tab', 'nonsense')
        ->assertSee('Unpaid Person')
        ->assertDontSee('Settled Person')
        ->assertSee('Unpaid (2)');
});

test('the tab is kept in the page address', function () {
    $admin = User::factory()->admin()->create();
    slpMixedRecords();

    Livewire::withQueryParams(['tab' => 'paid'])->actingAs($admin)->test(SlpTabs::class)
        ->assertSet('tab', 'paid')
        ->assertSee('Settled Person')
        ->assertDontSee('Unpaid Person');
});

test('the tabs have their own empty states', function () {
    $admin = User::factory()->admin()->create();

    SalaryRecord::factory()->paid()->create();

    Livewire::actingAs($admin)->test(SlpTabs::class)
        ->assertSee('No unpaid salary records')
        ->assertSee('Every prepared salary has been paid.')
        ->assertDontSee('No salary records yet');

    SalaryRecord::query()->delete();
    SalaryRecord::factory()->create();

    Livewire::actingAs($admin)->test(SlpTabs::class)->set('tab', 'paid')
        ->assertSee('No paid salary records yet')
        ->assertSee('Paid salaries appear here once a payment is recorded.');
});

test('with no records at all there are no tabs', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/salaries')
        ->assertSee('No salary records yet')
        ->assertDontSee('Unpaid (0)')
        ->assertDontSee('still to pay');
});

test('deleted records are not counted in the tabs', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    slpMixedRecords();
    SalaryRecord::where('salary_id', 'SAL-0001')->first()->deleteUnpaid();

    Livewire::actingAs($admin)->test(SlpTabs::class)
        ->assertSee('Unpaid (1)')
        ->assertSee('All (2)')
        ->assertSee('₱5,500.00 still to pay across 1 record');
});

test('unpaid rows have a pay button and paid rows do not', function () {
    $admin = User::factory()->admin()->create();
    $unpaid = SalaryRecord::factory()->create();
    $paid = SalaryRecord::factory()->paid()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $unpaid->employee_id]);

    $this->actingAs($admin)->get('/salaries?tab=all')
        ->assertSee(route('salaries.show', $unpaid).'#payment', false)
        ->assertDontSee(route('salaries.show', $paid).'#payment', false)
        ->assertSee(route('salaries.edit', $unpaid), false)
        ->assertDontSee(route('salaries.edit', $paid), false);
});

test('paying moves a record from the unpaid tab to the paid tab', function () {
    $admin = User::factory()->admin()->create();
    $record = slpRecord();

    Livewire::actingAs($admin)->test(SlpTabs::class)->assertSee('Maria Santos')->assertSee('Unpaid (1)');

    slpPanel($admin, $record)->call('markPaid');

    $page = Livewire::actingAs($admin)->test(SlpTabs::class)
        ->assertSee('No unpaid salary records')
        ->assertSee('Unpaid (0)')
        ->assertSee('Paid (1)');

    expect($page->instance()->records->isEmpty())->toBeTrue();

    $page->set('tab', 'paid')->assertSee('Dec 6, 2026');

    expect($page->instance()->records->pluck('id')->all())->toBe([$record->id]);
});

test('the list still runs the same number of queries however many records are listed', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/salaries?tab=all')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    SalaryRecord::factory()->count(3)->create();
    $small = $countQueries();

    SalaryRecord::factory()->count(10)->create();

    expect($countQueries())->toBe($small);
});