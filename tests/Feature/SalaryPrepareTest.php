<?php

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Livewire\Salaries\Create as PrepareSalaryPage;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

// A completed service for an employee, in a transaction paid at $paidAt.
function prepLine(
    Employee $employee,
    string $paidAt,
    float|int|string $price,
    float|int|string $discount = 0,
    ServiceStatus $status = ServiceStatus::Completed,
    string $paymentStatus = 'paid',
): TransactionDetail {
    $transaction = ServiceTransaction::factory()->create([
        'payment_status' => $paymentStatus,
        'paid_at' => $paymentStatus === 'paid' ? Carbon::parse($paidAt) : null,
    ]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => $price,
        'discount_amount' => $discount,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function prepFill(User $user, Employee $employee, array $values = [])
{
    $values = array_merge([
        'employee_id' => $employee->id,
        'pay_period_start' => '2026-11-01',
        'pay_period_end' => '2026-11-15',
        'basic_salary' => '5000',
    ], $values);

    $component = Livewire::actingAs($user)->test(PrepareSalaryPage::class);

    foreach ($values as $field => $value) {
        $component->set($field, (string) $value);
    }

    return $component;
}

function prepSave(User $user, Employee $employee, array $values = [])
{
    return prepFill($user, $employee, $values)->call('save');
}

function prepError($component, string $field): ?string
{
    return $component->instance()->getErrorBag()->first($field) ?: null;
}

test('guests are sent to login', function () {
    $this->get('/salaries/create')->assertRedirect('/login');
    $this->get('/salaries')->assertRedirect('/login');
});

test('front desk cannot open or use the salary pages', function () {
    $desk = User::factory()->frontDesk()->create();

    $this->actingAs($desk)->get('/salaries')->assertForbidden();
    $this->actingAs($desk)->get('/salaries/create')->assertForbidden();
    Livewire::actingAs($desk)->test(PrepareSalaryPage::class)->assertForbidden();
    Livewire::test(PrepareSalaryPage::class)->assertForbidden();
});

test('the admin can open the form, and the sidebar link no longer says soon', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/salaries/create')
        ->assertOk()
        ->assertSee('Save salary record')
        ->assertSee('Pay period start')
        ->assertSee('Basic salary')
        ->assertSee('Daily allowance rate')
        ->assertSee('Deductions')
        ->assertSee('Choose an employee and the pay period');

    $this->actingAs($admin)->get('/dashboard')->assertSee(route('salaries.index'), false);
});

test('the employee list shows active and inactive employees', function () {
    $admin = User::factory()->admin()->create();
    Employee::factory()->create(['full_name' => 'Maria Santos', 'job_title' => 'Therapist']);
    Employee::factory()->inactive()->create(['full_name' => 'Gone Person']);

    $this->actingAs($admin)->get('/salaries/create')
        ->assertSee('Maria Santos (EMP-001) · Therapist')
        ->assertSee('Gone Person (EMP-002)')
        ->assertSee('inactive');
});

test('the basic salary is offered from the employee previous record', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $withoutHistory = Employee::factory()->create();
    SalaryRecord::factory()->forPeriod('2026-09-01', '2026-09-15')->create(['employee_id' => $employee->id, 'basic_salary' => 6000]);
    SalaryRecord::factory()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $employee->id, 'basic_salary' => 7000]);

    Livewire::actingAs($admin)->test(PrepareSalaryPage::class)
        ->set('employee_id', (string) $employee->id)
        ->assertSet('basic_salary', '7000.00')
        ->set('employee_id', (string) $withoutHistory->id)
        ->assertSet('basic_salary', '')
        ->set('employee_id', '')
        ->assertSet('basic_salary', '');
});

test('the quick period buttons fill in the dates', function () {
    $admin = User::factory()->admin()->create();

    // With no dates entered, they work on last month (November).
    foreach ([
        'first_half' => ['2026-11-01', '2026-11-15'],
        'second_half' => ['2026-11-16', '2026-11-30'],
        'whole_month' => ['2026-11-01', '2026-11-30'],
        'last_month' => ['2026-11-01', '2026-11-30'],
    ] as $button => [$start, $end]) {
        Livewire::actingAs($admin)->test(PrepareSalaryPage::class)
            ->call('setPeriod', $button)
            ->assertSet('pay_period_start', $start)
            ->assertSet('pay_period_end', $end);
    }

    // Once a start date is entered, they work on that month.
    Livewire::actingAs($admin)->test(PrepareSalaryPage::class)
        ->set('pay_period_start', '2026-10-20')
        ->call('setPeriod', 'second_half')
        ->assertSet('pay_period_start', '2026-10-16')
        ->assertSet('pay_period_end', '2026-10-31')
        ->call('setPeriod', 'first_half')
        ->assertSet('pay_period_start', '2026-10-01')
        ->assertSet('pay_period_end', '2026-10-15')
        ->call('setPeriod', 'nonsense')
        ->assertSet('pay_period_start', '2026-10-01');

    // February is handled.
    Livewire::actingAs($admin)->test(PrepareSalaryPage::class)
        ->set('pay_period_start', '2027-02-10')
        ->call('setPeriod', 'second_half')
        ->assertSet('pay_period_start', '2027-02-16')
        ->assertSet('pay_period_end', '2027-02-28');
});

test('the review shows the breakdown and the services behind the commission', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    prepLine($employee, '2026-11-05 10:00', 500, 50);
    prepLine($employee, '2026-11-10 11:00', 350);
    prepLine($employee, '2026-11-20 15:00', 999);   // outside the period

    prepFill($admin, $employee, ['deductions' => '125.50', 'daily_allowance' => '150', 'allowance_days' => '10'])
        ->assertSee('Salary breakdown')
        ->assertSee('Commission (2 services, 30% of net)')
        ->assertSee('₱5,000.00')
        ->assertSee('₱240.00')
        ->assertSee('₱150.00 × 10 days')
        ->assertSee('₱1,500.00')
        ->assertSee('− ₱125.50')
        ->assertSee('₱6,614.50')
        ->assertSee('Services included in the commission')
        ->assertSee('ST-0001')
        ->assertSee('ST-0002')
        ->assertDontSee('ST-0003')
        ->assertSee('₱135.00')
        ->assertSee('₱105.00');
});

test('the review waits until the employee, period and basic salary are filled in', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepFill($admin, $employee, ['basic_salary' => ''])->assertSee('Choose an employee and the pay period')->assertDontSee('Net salary');
    prepFill($admin, $employee, ['pay_period_end' => ''])->assertSee('Choose an employee and the pay period');
    prepFill($admin, $employee, ['employee_id' => ''])->assertSee('Choose an employee and the pay period');
});

test('the review explains problems with the figures instead of failing', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepFill($admin, $employee, ['deductions' => '6000'])
        ->assertSee('The deductions cannot be more than the total earnings.');

    prepFill($admin, $employee, ['daily_allowance' => '150', 'allowance_days' => '16'])
        ->assertSee('The allowance days cannot be more than the 15 days in the pay period.');

    prepFill($admin, $employee, ['basic_salary' => 'abc'])->assertSee('The basic salary must be a number.');
});

test('the review says when a period has not ended or work is waiting for payment', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    prepLine($employee, '2026-11-20 10:00', 500, 0, ServiceStatus::Completed, 'unpaid');
    prepLine($employee, '2026-11-21 10:00', 400, 0, ServiceStatus::Completed, 'unpaid');

    prepFill($admin, $employee, ['pay_period_start' => '2026-12-01', 'pay_period_end' => '2026-12-06'])
        ->assertSee('This pay period has not ended yet')
        ->assertSee('2 completed services for this employee are waiting for payment');

    prepFill($admin, $employee)->assertDontSee('This pay period has not ended yet');
});

test('an employee with no eligible services shows an empty breakdown', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepFill($admin, $employee)
        ->assertSee('No completed services in transactions paid within this period.')
        ->assertSee('Commission (0 services, 30% of net)')
        ->assertSee('₱5,000.00');
});

test('a salary record is saved with the calculated amounts', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    prepLine($employee, '2026-11-05 10:00', 500, 50);
    prepLine($employee, '2026-11-10 11:00', 350);

    prepSave($admin, $employee, ['deductions' => '125.50', 'daily_allowance' => '150', 'allowance_days' => '10', 'notes' => 'Late twice'])
        ->assertHasNoErrors()
        ->assertRedirect(route('salaries.index'));

    $record = SalaryRecord::first();

    expect($record->salary_id)->toBe('SAL-0001')
        ->and($record->employee_id)->toBe($employee->id)
        ->and($record->pay_period_start->format('Y-m-d'))->toBe('2026-11-01')
        ->and($record->pay_period_end->format('Y-m-d'))->toBe('2026-11-15')
        ->and($record->basic_salary)->toBe('5000.00')
        ->and($record->total_commission)->toBe('240.00')
        ->and($record->allowance)->toBe('1500.00')
        ->and($record->deductions)->toBe('125.50')
        ->and($record->net_salary)->toBe('6614.50')
        ->and($record->notes)->toBe('Allowance: ₱150.00 × 10 days. Late twice')
        ->and($record->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($record->payment_date)->toBeNull()
        ->and($record->prepared_by)->toBe($admin->id)
        ->and(session('status'))->toBe('Salary record SAL-0001 for Maria Santos (Nov 1, 2026 to Nov 15, 2026) was prepared. Net salary: ₱6,614.50.');
});

test('a commission only employee can be saved with a basic salary of zero', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    prepLine($employee, '2026-11-05 10:00', 1000);

    prepSave($admin, $employee, ['basic_salary' => '0'])->assertHasNoErrors();

    $record = SalaryRecord::first();

    expect($record->basic_salary)->toBe('0.00')
        ->and($record->total_commission)->toBe('300.00')
        ->and($record->net_salary)->toBe('300.00')
        ->and($record->notes)->toBeNull();
});

test('only the inputs can be sent from the browser, never the totals', function () {
    foreach (['total_commission', 'net_salary', 'allowance', 'commission', 'net', 'salary_id', 'prepared_by', 'payment_status', 'payment_date'] as $property) {
        expect(property_exists(PrepareSalaryPage::class, $property))->toBeFalse();
    }
});

test('the saved amounts come from a fresh calculation, not from the preview', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    prepLine($employee, '2026-11-05 10:00', 500);

    $form = prepFill($admin, $employee, ['pay_period_end' => '2026-11-30']);
    $form->assertSee('₱150.00');

    // Another service is paid after the preview was shown.
    prepLine($employee, '2026-11-10 10:00', 1000);

    $form->call('save')->assertHasNoErrors();

    $record = SalaryRecord::first();

    expect($record->total_commission)->toBe('450.00')
        ->and($record->net_salary)->toBe('5450.00');
});

test('the commission counts only completed services in paid transactions of this employee within the period', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $other = Employee::factory()->create();
    prepLine($employee, '2026-11-05 10:00', 500);                                              // counts
    prepLine($employee, '2026-11-06 10:00', 400, 0, ServiceStatus::Cancelled);                 // cancelled
    prepLine($employee, '2026-11-07 10:00', 300, 0, ServiceStatus::Completed, 'unpaid');       // not paid
    prepLine($employee, '2026-10-31 23:59:59', 200);                                            // day before
    prepLine($employee, '2026-11-16 00:00:00', 200);                                            // day after
    prepLine($other, '2026-11-05 10:00', 9000);                                                 // someone else

    prepSave($admin, $employee)->assertHasNoErrors();

    expect(SalaryRecord::first()->total_commission)->toBe('150.00');
});

test('an inactive employee can be prepared', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->inactive()->create();
    prepLine($employee, '2026-11-05 10:00', 500);

    prepSave($admin, $employee)->assertHasNoErrors();

    expect(SalaryRecord::first()->total_commission)->toBe('150.00');
});

test('salary ids are generated one after another', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['pay_period_start' => '2026-10-01', 'pay_period_end' => '2026-10-15']);
    prepSave($admin, $employee, ['pay_period_start' => '2026-10-16', 'pay_period_end' => '2026-10-31']);

    expect(SalaryRecord::orderBy('id')->pluck('salary_id')->all())->toBe(['SAL-0001', 'SAL-0002']);
});

test('the employee and the pay period are validated', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['employee_id' => ''])->assertHasErrors(['employee_id' => 'required']);
    prepSave($admin, $employee, ['employee_id' => '99999'])->assertHasErrors(['employee_id' => 'exists']);
    prepSave($admin, $employee, ['employee_id' => 'abc'])->assertHasErrors(['employee_id']);

    foreach (['', 'not a date', '2026-02-31', '1999-12-31'] as $bad) {
        prepSave($admin, $employee, ['pay_period_start' => $bad])->assertHasErrors(['pay_period_start']);
    }

    foreach (['', 'not a date', '2026-02-31'] as $bad) {
        prepSave($admin, $employee, ['pay_period_end' => $bad])->assertHasErrors(['pay_period_end']);
    }

    $order = prepSave($admin, $employee, ['pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-15'])
        ->assertHasErrors(['pay_period_end']);

    expect(prepError($order, 'pay_period_end'))->toBe('The pay period cannot end before it starts.');
    expect(SalaryRecord::count())->toBe(0);
});

test('the pay period must have ended and cannot be longer than a year', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    foreach (['2026-12-06', '2026-12-31'] as $notEnded) {
        $form = prepSave($admin, $employee, ['pay_period_start' => '2026-12-01', 'pay_period_end' => $notEnded])
            ->assertHasErrors(['pay_period_end']);

        expect(prepError($form, 'pay_period_end'))->toContain('must have ended');
    }

    $long = prepSave($admin, $employee, ['pay_period_start' => '2025-01-01', 'pay_period_end' => '2026-01-02']);

    expect($long->instance()->formError)->toBe('The pay period cannot be longer than 366 days.');
    expect(SalaryRecord::count())->toBe(0);

    prepSave($admin, $employee, ['pay_period_start' => '2026-12-01', 'pay_period_end' => '2026-12-05'])->assertHasNoErrors();

    expect(SalaryRecord::count())->toBe(1);
});

test('the amounts must be clean and the basic salary is required', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['basic_salary' => ''])->assertHasErrors(['basic_salary' => 'required']);

    foreach (['abc', '-5', '10.005', '100000000', '1e3'] as $bad) {
        prepSave($admin, $employee, ['basic_salary' => $bad])->assertHasErrors(['basic_salary']);
        prepSave($admin, $employee, ['deductions' => $bad])->assertHasErrors(['deductions']);
        prepSave($admin, $employee, ['daily_allowance' => $bad, 'allowance_days' => '3'])->assertHasErrors(['daily_allowance']);
    }

    expect(SalaryRecord::count())->toBe(0);

    prepSave($admin, $employee, ['basic_salary' => '₱5,000.50'])->assertHasNoErrors();

    expect(SalaryRecord::first()->basic_salary)->toBe('5000.50');
});

test('the allowance needs both a rate and a number of days', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['daily_allowance' => '150', 'allowance_days' => ''])->assertHasErrors(['allowance_days' => 'required']);
    prepSave($admin, $employee, ['daily_allowance' => '', 'allowance_days' => '5'])->assertHasErrors(['daily_allowance' => 'required']);

    foreach (['1.5', 'abc', '-1'] as $bad) {
        prepSave($admin, $employee, ['daily_allowance' => '150', 'allowance_days' => $bad])->assertHasErrors(['allowance_days']);
    }

    $tooMany = prepSave($admin, $employee, ['daily_allowance' => '150', 'allowance_days' => '16']);

    expect($tooMany->instance()->formError)->toBe('The allowance days cannot be more than the 15 days in the pay period.');
    expect(SalaryRecord::count())->toBe(0);

    prepSave($admin, $employee, ['daily_allowance' => '', 'allowance_days' => ''])->assertHasNoErrors();

    expect(SalaryRecord::first()->allowance)->toBe('0.00');
});

test('deductions cannot be more than the total earnings', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    $form = prepSave($admin, $employee, ['deductions' => '5000.01']);

    expect($form->instance()->formError)->toBe('The deductions cannot be more than the total earnings.');
    expect(SalaryRecord::count())->toBe(0);

    prepSave($admin, $employee, ['deductions' => '5000'])->assertHasNoErrors();

    expect(SalaryRecord::first()->net_salary)->toBe('0.00');
});

test('the notes are cleaned and limited', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['notes' => "  Late\x07   twice\n\n and absent "])->assertHasNoErrors();

    expect(SalaryRecord::first()->notes)->toBe('Late twice and absent');

    prepSave($admin, $employee, ['pay_period_start' => '2026-10-01', 'pay_period_end' => '2026-10-15', 'notes' => str_repeat('a', 401)])
        ->assertHasErrors(['notes' => 'max']);

    prepSave($admin, $employee, [
        'pay_period_start' => '2026-10-01', 'pay_period_end' => '2026-10-15',
        'notes' => str_repeat('a', 400), 'daily_allowance' => '99999999.99', 'allowance_days' => '15',
    ])->assertHasNoErrors();

    expect(strlen(SalaryRecord::orderByDesc('id')->first()->notes))->toBeLessThanOrEqual(500);
});

test('an overlapping pay period for the same employee is refused with a clear message', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $employee->id]);

    foreach ([['2026-11-15', '2026-11-30'], ['2026-10-25', '2026-11-01'], ['2026-11-05', '2026-11-10'], ['2026-10-01', '2026-11-30']] as [$start, $end]) {
        $form = prepSave($admin, $employee, ['pay_period_start' => $start, 'pay_period_end' => $end]);

        expect($form->instance()->formError)->toContain('SAL-0001')->toContain('overlaps');
    }

    expect(SalaryRecord::count())->toBe(1);

    prepSave($admin, $employee, ['pay_period_start' => '2026-11-16', 'pay_period_end' => '2026-11-30'])->assertHasNoErrors();

    expect(SalaryRecord::count())->toBe(2);
});

test('other employees and deleted records do not block a pay period', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $employee = Employee::factory()->create();
    $other = Employee::factory()->create();
    SalaryRecord::factory()->create(['employee_id' => $other->id]);
    $deleted = SalaryRecord::factory()->create(['employee_id' => $employee->id]);
    $deleted->deleteUnpaid();

    prepSave($admin, $employee)->assertHasNoErrors();

    expect(SalaryRecord::count())->toBe(2);
});

test('a salary cannot be prepared when a saved commission breaks the 30 percent rule', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $line = prepLine($employee, '2026-11-05 10:00', 500);

    DB::table('transaction_details')->where('id', $line->id)->update(['commission' => 999]);

    prepFill($admin, $employee)->assertSee('do not match the 30% rule');

    $form = prepSave($admin, $employee);

    expect($form->instance()->formError)->toContain('do not match the 30% rule');
    expect(SalaryRecord::count())->toBe(0);
});

test('a failed form saves nothing', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    prepSave($admin, $employee, ['basic_salary' => '', 'deductions' => 'abc', 'pay_period_end' => '2026-12-31'])->assertHasErrors();

    expect(SalaryRecord::count())->toBe(0);
});

test('the salary page lists prepared records and shows the confirmation', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);

    $this->actingAs($admin)->get('/salaries')
        ->assertOk()
        ->assertSee('No salary records yet')
        ->assertSee(route('salaries.create'), false);

    SalaryRecord::factory()->create(['employee_id' => $employee->id, 'basic_salary' => 5300]);

    $this->actingAs($admin)
        ->withSession(['status' => 'Salary record SAL-0001 for Maria Santos (Nov 1, 2026 to Nov 15, 2026) was prepared. Net salary: ₱5,300.00.'])
        ->get('/salaries')
        ->assertSee('SAL-0001')
        ->assertSee('Maria Santos')
        ->assertSee('Nov 1, 2026 to Nov 15, 2026')
        ->assertSee('₱5,300.00')
        ->assertSee('Unpaid')
        ->assertSee('was prepared');
});

test('html in notes and names is escaped', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => '<script>alert(1)</script>']);

    prepSave($admin, $employee, ['notes' => '<script>alert(2)</script>'])->assertHasNoErrors();

    $this->actingAs($admin)->get('/salaries/create')->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($admin)->get('/salaries')->assertDontSee('<script>alert(1)</script>', false);
});