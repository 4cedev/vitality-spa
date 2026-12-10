<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Livewire\Salaries\Create as PrepareSalaryForm;
use App\Livewire\Salaries\Edit as EditSalaryPage;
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

// A completed service in a transaction paid at $paidAt, with amounts calculated as the app does.
function corrLine(Employee $employee, string $paidAt, float|int|string $price, float|int|string $discount = 0): TransactionDetail
{
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse($paidAt)]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => $price,
        'discount_amount' => $discount,
        'service_status' => ServiceStatus::Completed,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

// A record prepared the way the preparation form prepares it.
function corrRecord(Employee $employee, string $start = '2026-11-01', string $end = '2026-11-30', array $inputs = []): SalaryRecord
{
    $inputs = array_merge(['basic' => 5000, 'deductions' => 0, 'rate' => 0, 'days' => 0, 'notes' => null], $inputs);

    $calc = SalaryCalculator::calculate($employee, $start, $end, $inputs['basic'], $inputs['deductions'], $inputs['rate'], $inputs['days']);

    $notes = collect([
        $calc->allowanceCents > 0 ? SalaryRecord::allowanceNote($calc->dailyAllowanceCents, $calc->allowanceDays) : null,
        $inputs['notes'],
    ])->filter()->implode(' ');

    return SalaryRecord::factory()->create(array_merge($calc->toRecordAttributes(), ['notes' => $notes !== '' ? $notes : null]));
}

// An employee with the worked example: net 450 and 350, so commission 240 in November.
function corrEmployee(): Employee
{
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    corrLine($employee, '2026-11-05 10:00', 500, 50);
    corrLine($employee, '2026-11-10 11:00', 350);

    return $employee;
}

function corrEdit(User $user, SalaryRecord $record, array $values = [])
{
    $component = Livewire::actingAs($user)->test(EditSalaryPage::class, ['record' => $record]);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component;
}

function corrSave(User $user, SalaryRecord $record, array $values = [])
{
    return corrEdit($user, $record, $values)->call('save');
}

test('guests are sent to login', function () {
    $record = SalaryRecord::factory()->create();

    $this->get(route('salaries.edit', $record))->assertRedirect('/login');
    Livewire::test(EditSalaryPage::class, ['record' => $record])->assertForbidden();
});

test('front desk cannot open or use the edit form', function () {
    $desk = User::factory()->frontDesk()->create();
    $record = SalaryRecord::factory()->create();

    $this->actingAs($desk)->get(route('salaries.edit', $record))->assertForbidden();
    Livewire::actingAs($desk)->test(EditSalaryPage::class, ['record' => $record])->assertForbidden();
});

test('every salary edit page follows the permission rules', function () {
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();
    SalaryRecord::factory()->create();
    SalaryRecord::factory()->paid()->create();

    $pages = [
        // [url, front desk status, admin status]
        ['/salaries/SAL-0001/edit', 403, 200],
        ['/salaries/SAL-0002/edit', 403, 302],
        ['/salaries/SAL-9999/edit', 404, 404],
        ['/salaries/abc/edit', 404, 404],
    ];

    foreach ($pages as [$url, $deskStatus]) {
        $this->actingAs($desk)->get($url)->assertStatus($deskStatus);
    }

    foreach ($pages as [$url, , $adminStatus]) {
        $this->actingAs($admin)->get($url)->assertStatus($adminStatus);
    }
});

test('the edit page of a paid record sends the admin back to the details with a message', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->paid()->create();

    $this->actingAs($admin)->get(route('salaries.edit', $record))
        ->assertRedirect(route('salaries.show', $record))
        ->assertSessionHas('error', 'A paid salary record cannot be changed.');
});

test('the edit page shows the fixed fields read only', function () {
    $admin = User::factory()->admin()->create();
    $employee = corrEmployee();
    $record = corrRecord($employee);

    $this->actingAs($admin)->get(route('salaries.edit', $record))
        ->assertOk()
        ->assertSee('Salary ID')
        ->assertSee('SAL-0001')
        ->assertSee('Maria Santos (EMP-001)')
        ->assertSee('Nov 1, 2026 to Nov 30, 2026')
        ->assertSee('Prepared by')
        ->assertSee('cannot be changed')
        ->assertSee('Save changes')
        ->assertSee('Delete salary record');

    foreach (['salary_id', 'employee_id', 'pay_period_start', 'pay_period_end', 'total_commission', 'net_salary', 'prepared_by', 'payment_status', 'payment_date'] as $property) {
        expect(property_exists(EditSalaryPage::class, $property))->toBeFalse();
    }
});

test('the form loads the current figures, allowance and notes', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-30', [
        'basic' => 5000, 'deductions' => '125.50', 'rate' => 150, 'days' => 10, 'notes' => 'Late twice',
    ]);

    corrEdit($admin, $record)
        ->assertSet('basic_salary', '5000.00')
        ->assertSet('deductions', '125.50')
        ->assertSet('daily_allowance', '150.00')
        ->assertSet('allowance_days', '10')
        ->assertSet('notes', 'Late twice');
});

test('a record without an allowance loads empty allowance fields and notes', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrEdit($admin, $record)
        ->assertSet('daily_allowance', '')
        ->assertSet('allowance_days', '')
        ->assertSet('notes', '');
});

test('the admin can correct every editable figure and the net salary is recalculated', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-30', ['basic' => 5000, 'notes' => 'Late twice']);

    expect($record->net_salary)->toBe('5240.00');

    corrSave($admin, $record, [
        'basic_salary' => '₱6,000.50',
        'deductions' => '100',
        'daily_allowance' => '200',
        'allowance_days' => '5',
        'notes' => 'Advance deducted',
    ])->assertHasNoErrors()->assertRedirect(route('salaries.show', $record));

    $fresh = $record->fresh();

    // 6,000.50 + 240.00 commission + (200 x 5 = 1,000.00) - 100.00
    expect($fresh->basic_salary)->toBe('6000.50')
        ->and($fresh->total_commission)->toBe('240.00')
        ->and($fresh->allowance)->toBe('1000.00')
        ->and($fresh->deductions)->toBe('100.00')
        ->and($fresh->net_salary)->toBe('7140.50')
        ->and($fresh->notes)->toBe('Allowance: ₱200.00 × 5 days. Advance deducted')
        ->and(session('status'))->toBe('SAL-0001 was updated. Net salary: ₱7,140.50.');
});

test('the deductions can be corrected', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-30', ['deductions' => 500]);

    expect($record->net_salary)->toBe('4740.00');

    corrSave($admin, $record, ['deductions' => '200'])->assertHasNoErrors();

    expect($record->fresh()->deductions)->toBe('200.00')
        ->and($record->fresh()->net_salary)->toBe('5040.00');
});

test('the basic salary can be corrected to zero for a commission only employee', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrSave($admin, $record, ['basic_salary' => '0'])->assertHasNoErrors();

    expect($record->fresh()->net_salary)->toBe('240.00');
});

test('the allowance can be changed and cleared, and the notes keep what the owner typed', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-30', ['rate' => 150, 'days' => 10, 'notes' => 'Late twice']);

    corrSave($admin, $record, ['daily_allowance' => '200', 'allowance_days' => '5'])->assertHasNoErrors();

    expect($record->fresh()->allowance)->toBe('1000.00')
        ->and($record->fresh()->notes)->toBe('Allowance: ₱200.00 × 5 days. Late twice');

    corrSave($admin, $record->fresh(), ['daily_allowance' => '', 'allowance_days' => ''])->assertHasNoErrors();

    expect($record->fresh()->allowance)->toBe('0.00')
        ->and($record->fresh()->notes)->toBe('Late twice')
        ->and($record->fresh()->net_salary)->toBe('5240.00');
});

test('the notes can be corrected on their own', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-30', ['notes' => 'Late twice']);

    corrSave($admin, $record, ['notes' => "  Late\x07  three   times "])->assertHasNoErrors();

    expect($record->fresh()->notes)->toBe('Late three times')
        ->and($record->fresh()->net_salary)->toBe('5240.00');
});

test('editing keeps the employee, period, id, preparer and creation time and creates no duplicate', function () {
    $preparer = User::factory()->admin()->create();
    $admin = User::factory()->admin()->create();
    $employee = corrEmployee();
    $record = corrRecord($employee);
    $record->forceFill(['prepared_by' => $preparer->id])->save();
    $before = $record->fresh();

    $this->travel(5)->minutes();

    corrSave($admin, $record, ['basic_salary' => '6000', 'notes' => 'Corrected'])->assertHasNoErrors();

    $after = $record->fresh();

    expect(SalaryRecord::count())->toBe(1)
        ->and($after->salary_id)->toBe('SAL-0001')
        ->and($after->employee_id)->toBe($employee->id)
        ->and($after->pay_period_start->format('Y-m-d'))->toBe('2026-11-01')
        ->and($after->pay_period_end->format('Y-m-d'))->toBe('2026-11-30')
        ->and($after->prepared_by)->toBe($preparer->id)
        ->and($after->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($after->created_at->equalTo($before->created_at))->toBeTrue()
        ->and($after->updated_at->greaterThan($before->updated_at))->toBeTrue();
});

test('the commission is recalculated from the saved transactions when the record is saved', function () {
    $admin = User::factory()->admin()->create();
    $employee = corrEmployee();
    $record = corrRecord($employee);

    expect($record->total_commission)->toBe('240.00');

    // Another service in the period, found later.
    corrLine($employee, '2026-11-25 10:00', 1000);

    corrEdit($admin, $record)
        ->assertSee('The saved commission is ₱240.00')
        ->call('save')
        ->assertHasNoErrors();

    expect($record->fresh()->total_commission)->toBe('540.00')
        ->and($record->fresh()->net_salary)->toBe('5540.00')
        ->and(session('status'))->toBe('SAL-0001 was updated. Net salary: ₱5,540.00. The commission was recalculated from ₱240.00 to ₱540.00.');
});

test('saving without changes says so and leaves the record alone', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());
    $before = $record->fresh();

    $this->travel(5)->minutes();

    corrSave($admin, $record)->assertHasNoErrors();

    expect(session('status'))->toBe('No changes were made to SAL-0001.')
        ->and($record->fresh()->updated_at->equalTo($before->updated_at))->toBeTrue();
});

test('the live breakdown shows the corrected figures', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrEdit($admin, $record, ['basic_salary' => '6000', 'deductions' => '100', 'daily_allowance' => '200', 'allowance_days' => '5'])
        ->assertSee('Updated breakdown')
        ->assertSee('Commission (2 services, 30% of net)')
        ->assertSee('₱6,000.00')
        ->assertSee('₱240.00')
        ->assertSee('₱1,000.00')
        ->assertSee('− ₱100.00')
        ->assertSee('₱7,140.00');
});

test('the live breakdown explains problems instead of failing', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrEdit($admin, $record, ['deductions' => '99999'])->assertSee('The deductions cannot be more than the total earnings.');
    corrEdit($admin, $record, ['basic_salary' => ''])->assertSee('Enter the basic salary to see the breakdown.');
});

test('the amounts and notes are validated', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrSave($admin, $record, ['basic_salary' => ''])->assertHasErrors(['basic_salary' => 'required']);

    foreach (['abc', '-5', '10.005', '100000000', '1e3'] as $bad) {
        corrSave($admin, $record, ['basic_salary' => $bad])->assertHasErrors(['basic_salary']);
        corrSave($admin, $record, ['deductions' => $bad])->assertHasErrors(['deductions']);
        corrSave($admin, $record, ['daily_allowance' => $bad, 'allowance_days' => '3'])->assertHasErrors(['daily_allowance']);
    }

    corrSave($admin, $record, ['daily_allowance' => '150', 'allowance_days' => ''])->assertHasErrors(['allowance_days' => 'required']);
    corrSave($admin, $record, ['daily_allowance' => '', 'allowance_days' => '5'])->assertHasErrors(['daily_allowance' => 'required']);

    foreach (['1.5', 'abc', '-1'] as $bad) {
        corrSave($admin, $record, ['daily_allowance' => '150', 'allowance_days' => $bad])->assertHasErrors(['allowance_days']);
    }

    corrSave($admin, $record, ['notes' => str_repeat('a', 401)])->assertHasErrors(['notes' => 'max']);

    $fresh = $record->fresh();

    expect($fresh->basic_salary)->toBe('5000.00')
        ->and($fresh->deductions)->toBe('0.00')
        ->and($fresh->net_salary)->toBe('5240.00');
});

test('the allowance days cannot be more than the days in the pay period', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee(), '2026-11-01', '2026-11-15');

    $form = corrSave($admin, $record, ['daily_allowance' => '150', 'allowance_days' => '16']);

    expect($form->instance()->formError)->toBe('The allowance days cannot be more than the 15 days in the pay period.');
    expect($record->fresh()->allowance)->toBe('0.00');
});

test('the deductions cannot be more than the total earnings', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    $form = corrSave($admin, $record, ['deductions' => '5240.01']);

    expect($form->instance()->formError)->toBe('The deductions cannot be more than the total earnings.');
    expect($record->fresh()->deductions)->toBe('0.00');

    corrSave($admin, $record, ['deductions' => '5240'])->assertHasNoErrors();

    expect($record->fresh()->net_salary)->toBe('0.00');
});

test('the edit form applies the same rules as the prepare form', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $record = corrRecord($employee, '2026-10-01', '2026-10-15');

    foreach (['abc', '-5', '10.005', '100000000', '1e3'] as $bad) {
        $prepare = Livewire::actingAs($admin)->test(PrepareSalaryForm::class)
            ->set('employee_id', (string) $employee->id)
            ->set('pay_period_start', '2026-11-01')
            ->set('pay_period_end', '2026-11-15');

        foreach (['basic_salary', 'deductions'] as $field) {
            $prepareForm = clone $prepare;
            $prepare->set('basic_salary', $field === 'basic_salary' ? $bad : '5000')
                ->set('deductions', $field === 'deductions' ? $bad : '')
                ->call('save')
                ->assertHasErrors([$field]);

            corrEdit($admin, $record, [
                'basic_salary' => $field === 'basic_salary' ? $bad : '5000',
                'deductions' => $field === 'deductions' ? $bad : '',
            ])->call('save')->assertHasErrors([$field]);
        }
    }
});

test('a salary cannot be saved when a saved commission breaks the 30 percent rule', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $line = corrLine($employee, '2026-11-05 10:00', 500);
    $record = corrRecord($employee);

    DB::table('transaction_details')->where('id', $line->id)->update(['commission' => 999]);

    corrEdit($admin, $record)->assertSee('do not match the 30% rule');

    $form = corrSave($admin, $record, ['basic_salary' => '6000']);

    expect($form->instance()->formError)->toContain('do not match the 30% rule');
    expect($record->fresh()->basic_salary)->toBe('5000.00');
});

test('an allowance that was not entered as a rate and days is shown as one day', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['allowance' => 500, 'notes' => 'Manual note']);

    corrEdit($admin, $record)
        ->assertSet('daily_allowance', '500.00')
        ->assertSet('allowance_days', '1')
        ->assertSet('notes', 'Manual note')
        ->assertSee('shown as one day at the full amount');

    corrSave($admin, $record)->assertHasNoErrors();

    expect($record->fresh()->allowance)->toBe('500.00')
        ->and($record->fresh()->notes)->toBe('Allowance: ₱500.00 × 1 day. Manual note')
        ->and($record->fresh()->net_salary)->toBe('10500.00');
});

test('a stale allowance line that no longer matches the saved allowance is replaced', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['allowance' => 500, 'notes' => 'Allowance: ₱100.00 × 3 days.']);

    corrEdit($admin, $record)->assertSet('daily_allowance', '500.00')->assertSet('allowance_days', '1')->assertSet('notes', '');

    corrSave($admin, $record)->assertHasNoErrors();

    expect($record->fresh()->notes)->toBe('Allowance: ₱500.00 × 1 day.');
});

test('a record that was paid while the form was open cannot be saved', function () {
    $admin = User::factory()->admin()->create();
    $payer = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    $form = corrEdit($admin, $record, ['basic_salary' => '9999']);

    SalaryRecord::find($record->id)->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-05', 'paid_by' => $payer->id])->save();

    $form->call('save')->assertSee('has been paid, so it can no longer be changed');

    expect($record->fresh()->basic_salary)->toBe('5000.00');
});

test('an edit based on an out of date form is refused', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    $form = corrEdit($admin, $record);

    DB::table('salary_records')->where('id', $record->id)->update(['notes' => 'Changed elsewhere', 'updated_at' => now()->addMinutes(5)]);

    $form->set('basic_salary', '9999')->call('save')
        ->assertSee('changed by someone else while you were editing');

    expect($record->fresh()->basic_salary)->toBe('5000.00')
        ->and($record->fresh()->notes)->toBe('Changed elsewhere');
});

test('a record deleted while editing sends you back to the list', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    $form = corrEdit($admin, $record);

    SalaryRecord::find($record->id)->deleteUnpaid();

    $form->set('basic_salary', '6000')->assertRedirect(route('salaries.index'));

    expect(session('status'))->toBe('That salary record no longer exists.');

    corrEdit($admin, SalaryRecord::factory()->create())->call('save')->assertHasNoErrors();
});

test('the admin can delete an unpaid record, which is only hidden and frees its period', function () {
    $admin = User::factory()->admin()->create();
    $employee = corrEmployee();
    $record = corrRecord($employee);

    corrEdit($admin, $record)->call('delete')->assertRedirect(route('salaries.index'));

    $trashed = SalaryRecord::withTrashed()->find($record->id);

    expect(SalaryRecord::count())->toBe(0)
        ->and($trashed->deleted_at)->not->toBeNull()
        ->and($trashed->deleted_by)->toBe($admin->id)
        ->and(session('status'))->toBe('Salary record SAL-0001 was deleted.');

    $this->actingAs($admin)->get('/salaries/SAL-0001')->assertNotFound();
    $this->actingAs($admin)->get('/salaries/SAL-0001/edit')->assertNotFound();

    // The employee's period can be prepared again, with a new number.
    expect(corrRecord($employee)->salary_id)->toBe('SAL-0002');
});

test('a paid record cannot be deleted, even from a form that was open before it was paid', function () {
    $admin = User::factory()->admin()->create();
    $payer = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    $form = corrEdit($admin, $record);

    SalaryRecord::find($record->id)->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-05', 'paid_by' => $payer->id])->save();

    $form->call('delete')->assertSee('A paid salary record cannot be deleted.');

    expect(SalaryRecord::count())->toBe(1)
        ->and($record->fresh()->deleted_by)->toBeNull();
});

test('the model locks every figure of a paid record', function () {
    $other = Employee::factory()->create();
    $record = SalaryRecord::factory()->paid()->create(['basic_salary' => 5000, 'notes' => 'Original note']);

    $changes = [
        ['basic_salary', 9999],
        ['allowance', 10],
        ['deductions', 10],
        ['total_commission', 10],
        ['net_salary', 1],
        ['notes', 'Changed note'],
        ['employee_id', $other->id],
        ['pay_period_start', '2026-10-01'],
        ['pay_period_end', '2026-11-20'],
    ];

    foreach ($changes as [$field, $value]) {
        expect(fn () => $record->forceFill([$field => $value])->save())
            ->toThrow(DomainException::class, 'A paid salary record cannot be changed.');

        $record = $record->fresh();
    }

    expect($record->basic_salary)->toBe('5000.00')
        ->and($record->notes)->toBe('Original note')
        ->and($record->employee_id)->not->toBe($other->id)
        ->and($record->net_salary)->toBe('5000.00');
});

test('a paid record can still be saved without changes and can still be marked paid from unpaid', function () {
    $paid = SalaryRecord::factory()->paid()->create();

    $paid->touch();
    $paid->save();

    expect($paid->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    $unpaid = SalaryRecord::factory()->create();
    $unpaid->update(['basic_salary' => 7000, 'notes' => 'Fine while unpaid']);
    $unpaid->forceFill(['payment_status' => 'paid', 'payment_date' => '2026-12-05', 'paid_by' => User::factory()->create()->id])->save();

    expect($unpaid->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($unpaid->fresh()->basic_salary)->toBe('7000.00');
});

test('the allowance note is written and read back the same way', function () {
    expect(SalaryRecord::allowanceNote(15000, 10))->toBe('Allowance: ₱150.00 × 10 days.')
        ->and(SalaryRecord::allowanceNote(150050, 1))->toBe('Allowance: ₱1,500.50 × 1 day.');

    $split = fn (?string $notes) => (new SalaryRecord)->forceFill(['notes' => $notes])->splitNotes();

    expect($split('Allowance: ₱150.00 × 10 days. Late twice'))->toBe(['rate' => 15000, 'days' => 10, 'user_notes' => 'Late twice', 'parsed' => true])
        ->and($split('Allowance: ₱1,500.50 × 1 day.'))->toBe(['rate' => 150050, 'days' => 1, 'user_notes' => '', 'parsed' => true])
        ->and($split('Late twice'))->toBe(['rate' => 0, 'days' => 0, 'user_notes' => 'Late twice', 'parsed' => false])
        ->and($split(null))->toBe(['rate' => 0, 'days' => 0, 'user_notes' => '', 'parsed' => false])
        ->and($split('Please note Allowance: ₱150.00 × 10 days.')['parsed'])->toBeFalse();
});

test('the prepare form and the edit form write the allowance note identically', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    Livewire::actingAs($admin)->test(PrepareSalaryForm::class)
        ->set('employee_id', (string) $employee->id)
        ->set('pay_period_start', '2026-11-01')
        ->set('pay_period_end', '2026-11-15')
        ->set('basic_salary', '5000')
        ->set('daily_allowance', '150')
        ->set('allowance_days', '10')
        ->set('notes', 'Late twice')
        ->call('save')
        ->assertHasNoErrors();

    $record = SalaryRecord::first();

    expect($record->notes)->toBe('Allowance: ₱150.00 × 10 days. Late twice');

    corrEdit($admin, $record)->assertSet('daily_allowance', '150.00')->assertSet('allowance_days', '10')->assertSet('notes', 'Late twice');

    corrSave($admin, $record)->assertHasNoErrors();

    expect($record->fresh()->notes)->toBe('Allowance: ₱150.00 × 10 days. Late twice');
});

test('the details page shows an edit button for unpaid records only, and the messages', function () {
    $admin = User::factory()->admin()->create();
    $unpaid = SalaryRecord::factory()->create();
    $paid = SalaryRecord::factory()->paid()->create();

    $this->actingAs($admin)->get(route('salaries.show', $unpaid))->assertSee(route('salaries.edit', $unpaid), false);
    $this->actingAs($admin)->get(route('salaries.show', $paid))->assertDontSee(route('salaries.edit', $paid), false);

    $this->actingAs($admin)->withSession(['status' => 'SAL-0001 was updated. Net salary: ₱5,000.00.'])
        ->get(route('salaries.show', $unpaid))->assertSee('SAL-0001 was updated.');

    $this->actingAs($admin)->withSession(['error' => 'A paid salary record cannot be changed.'])
        ->get(route('salaries.show', $paid))->assertSee('A paid salary record cannot be changed.');
});

test('the list shows an edit button for unpaid records only', function () {
    $admin = User::factory()->admin()->create();
    $unpaid = SalaryRecord::factory()->create();
    $paid = SalaryRecord::factory()->paid()->create();

    $this->actingAs($admin)->get('/salaries')
        ->assertSee(route('salaries.edit', $unpaid), false)
        ->assertDontSee(route('salaries.edit', $paid), false);
});

test('the changes show on the list and the details page', function () {
    $admin = User::factory()->admin()->create();
    $record = corrRecord(corrEmployee());

    corrSave($admin, $record, ['basic_salary' => '6000', 'notes' => 'Corrected figures'])->assertHasNoErrors();

    $this->actingAs($admin)->get('/salaries')->assertSee('₱6,000.00')->assertSee('₱6,240.00');
    $this->actingAs($admin)->get(route('salaries.show', $record))->assertSee('Corrected figures')->assertSee('₱6,240.00');
});

test('html in notes is escaped on the edit page', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['notes' => '<script>alert(2)</script>']);

    $this->actingAs($admin)->get(route('salaries.edit', $record))->assertDontSee('<script>alert(2)</script>', false);
});