<?php

use App\Enums\ServiceStatus;
use App\Livewire\Salaries\Index as SalaryList;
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

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

// A service line for an employee, in a transaction with the given payment status.
function salaryPageLine(
    Employee $employee,
    string $paidAt,
    float|int|string $price,
    float|int|string $discount = 0,
    string $serviceName = 'Swedish Massage',
    ServiceStatus $status = ServiceStatus::Completed,
    string $paymentStatus = 'paid',
): TransactionDetail {
    $transaction = ServiceTransaction::factory()->create([
        'payment_status' => $paymentStatus,
        'paid_at' => $paymentStatus === 'paid' ? Carbon::parse($paidAt) : null,
    ]);

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => Service::factory()->create(['service_name' => $serviceName])->id,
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

// A record prepared the way the preparation form prepares it, from real services.
function salaryPageRecord(Employee $employee, string $start, string $end, array $inputs = []): SalaryRecord
{
    $inputs = array_merge(['basic' => 5000, 'deductions' => 0, 'rate' => 0, 'days' => 0, 'notes' => null], $inputs);

    $calc = SalaryCalculator::calculate($employee, $start, $end, $inputs['basic'], $inputs['deductions'], $inputs['rate'], $inputs['days']);

    return SalaryRecord::factory()->create(array_merge($calc->toRecordAttributes(), ['notes' => $inputs['notes']]));
}

function salaryPageList(User $user)
{
    return Livewire::actingAs($user)->test(SalaryList::class);
}

test('guests are sent to login', function () {
    $record = SalaryRecord::factory()->create();

    $this->get('/salaries')->assertRedirect('/login');
    $this->get(route('salaries.show', $record))->assertRedirect('/login');
    Livewire::test(SalaryList::class)->assertForbidden();
});

test('front desk cannot open any salary page', function () {
    $desk = User::factory()->frontDesk()->create();
    $record = SalaryRecord::factory()->create();

    $this->actingAs($desk)->get('/salaries')->assertForbidden();
    $this->actingAs($desk)->get(route('salaries.show', $record))->assertForbidden();
    Livewire::actingAs($desk)->test(SalaryList::class)->assertForbidden();
});

test('every salary page follows the permission rules', function () {
    $admin = User::factory()->admin()->create();
    $desk = User::factory()->frontDesk()->create();
    SalaryRecord::factory()->create();

    $pages = [
        // [url, front desk status, admin status]
        ['/salaries', 403, 200],
        ['/salaries/create', 403, 200],
        ['/salaries/SAL-0001', 403, 200],
        ['/salaries/SAL-9999', 404, 404],
        ['/salaries/abc', 404, 404],
    ];

    foreach ($pages as [$url, $deskStatus]) {
        $this->actingAs($desk)->get($url)->assertStatus($deskStatus);
    }

    foreach ($pages as [$url, , $adminStatus]) {
        $this->actingAs($admin)->get($url)->assertStatus($adminStatus);
    }
});

test('the sidebar link to salary is for admins only', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/dashboard')->assertSee(route('salaries.index'), false);
    $this->actingAs(User::factory()->frontDesk()->create())->get('/dashboard')->assertDontSee(route('salaries.index'), false);
});

test('the list shows every required column and value', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos']);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create([
        'employee_id' => $employee->id,
        'basic_salary' => 5000,
        'total_commission' => '240.50',
        'allowance' => 1500,
        'deductions' => '125.25',
    ]);

    $this->actingAs($admin)->get('/salaries')
        ->assertOk()
        ->assertSee('Salary ID')
        ->assertSee('Employee')
        ->assertSee('Pay Period')
        ->assertSee('Basic Salary')
        ->assertSee('Commission')
        ->assertSee('Allowance')
        ->assertSee('Deductions')
        ->assertSee('Net Salary')
        ->assertSee('Payment')
        ->assertSee('SAL-0001')
        ->assertSee('Maria Santos')
        ->assertSee('EMP-001')
        ->assertSee('Nov 1, 2026 to Nov 15, 2026')
        ->assertSee('₱5,000.00')
        ->assertSee('₱240.50')
        ->assertSee('₱1,500.00')
        ->assertSee('₱125.25')
        ->assertSee('₱6,615.25')
        ->assertSee('Unpaid')
        ->assertSee('View');
});

test('money is formatted with the peso sign, thousands separators and two decimals', function () {
    $admin = User::factory()->admin()->create();
    SalaryRecord::factory()->create(['basic_salary' => '1234567.89']);

    $this->actingAs($admin)->get('/salaries')->assertSee('₱1,234,567.89')->assertSee('₱0.00');
});

test('a paid record shows its payment date and an unpaid one does not', function () {
    $admin = User::factory()->admin()->create();
    SalaryRecord::factory()->paid()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => Employee::factory()->create(['full_name' => 'Paid Person'])->id]);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => Employee::factory()->create(['full_name' => 'Unpaid Person'])->id]);

    $this->actingAs($admin)->get('/salaries?tab=all')
        ->assertSee('Paid Person')
        ->assertSee('Unpaid Person')
        ->assertSee('Paid')
        ->assertSee('Unpaid')
        ->assertSee('Dec 6, 2026');
});

test('the newest pay period comes first and ties show the later record first', function () {
    $admin = User::factory()->admin()->create();
    $named = fn (string $name) => Employee::factory()->create(['full_name' => $name])->id;

    SalaryRecord::factory()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $named('Oldest Period')]);
    SalaryRecord::factory()->forPeriod('2026-11-16', '2026-11-30')->create(['employee_id' => $named('Newest Period')]);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $named('Middle Period One')]);
    SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-15')->create(['employee_id' => $named('Middle Period Two')]);

    $this->actingAs($admin)->get('/salaries')
        ->assertSeeInOrder(['Newest Period', 'Middle Period Two', 'Middle Period One', 'Oldest Period']);
});

test('the list is paginated fifteen per page and the header counts every record', function () {
    $admin = User::factory()->admin()->create();
    SalaryRecord::factory()->count(16)->create();

    salaryPageList($admin)
        ->assertSee('16 salary records')
        ->assertSee('SAL-0016')
        ->assertSee('SAL-0002')
        ->assertDontSee('SAL-0001');
});

test('the header uses the singular for one record', function () {
    $admin = User::factory()->admin()->create();
    SalaryRecord::factory()->create();

    salaryPageList($admin)->assertSee('1 salary record')->assertDontSee('1 salary records');
});

test('an empty state shows when there are no salary records', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/salaries')
        ->assertOk()
        ->assertSee('No salary records yet')
        ->assertSee('0 salary records')
        ->assertSee(route('salaries.create'), false);
});

test('the list shows the confirmation message', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->withSession(['status' => 'Salary record SAL-0001 for Maria Santos (Nov 1, 2026 to Nov 15, 2026) was prepared. Net salary: ₱5,300.00.'])
        ->get('/salaries')
        ->assertSee('was prepared');
});

test('deleted records are not listed and their page is gone', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $record = SalaryRecord::factory()->create(['employee_id' => Employee::factory()->create(['full_name' => 'Mistaken Entry'])->id]);

    $record->deleteUnpaid();

    $this->get('/salaries')->assertDontSee('Mistaken Entry')->assertSee('No salary records yet');
    $this->get('/salaries/SAL-0001')->assertNotFound();
});

test('html in employee names is escaped', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['employee_id' => Employee::factory()->create(['full_name' => '<script>alert(1)</script>'])->id]);

    $this->actingAs($admin)->get('/salaries')->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($admin)->get(route('salaries.show', $record))->assertDontSee('<script>alert(1)</script>', false);
});

test('the list runs the same number of queries however many records are listed', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/salaries')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    SalaryRecord::factory()->count(3)->create();
    $small = $countQueries();

    SalaryRecord::factory()->count(10)->create();

    expect($countQueries())->toBe($small);
});

test('the view link opens the right record', function () {
    $admin = User::factory()->admin()->create();
    SalaryRecord::factory()->create(['employee_id' => Employee::factory()->create(['full_name' => 'First Person'])->id]);
    $second = SalaryRecord::factory()->create(['employee_id' => Employee::factory()->create(['full_name' => 'Second Person'])->id]);

    $this->actingAs($admin)->get('/salaries')->assertSee(route('salaries.show', $second), false);

    $this->actingAs($admin)->get('/salaries/SAL-0002')
        ->assertOk()
        ->assertSee('Second Person')
        ->assertDontSee('First Person');
});

test('the details page shows the complete breakdown and record information', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create(['full_name' => 'Maria Santos', 'job_title' => 'Therapist']);
    salaryPageLine($employee, '2026-11-05 10:00', 500, 50);
    salaryPageLine($employee, '2026-11-10 11:00', 350);

    $record = salaryPageRecord($employee, '2026-11-01', '2026-11-30', [
        'deductions' => '125.50', 'rate' => 150, 'days' => 10, 'notes' => 'Allowance: ₱150.00 × 10 days. Late twice',
    ]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertOk()
        ->assertSee('Salary breakdown')
        ->assertSee('Basic salary')
        ->assertSee('₱5,000.00')
        ->assertSee('Commission (2 services, 30% of net)')
        ->assertSee('₱240.00')
        ->assertSee('Allowance')
        ->assertSee('₱1,500.00')
        ->assertSee('Total earnings')
        ->assertSee('₱6,740.00')
        ->assertSee('− ₱125.50')
        ->assertSee('Net salary')
        ->assertSee('₱6,614.50')
        ->assertSee('SAL-0001')
        ->assertSee('Maria Santos')
        ->assertSee('EMP-001')
        ->assertSee('Therapist')
        ->assertSee('Nov 1, 2026 to Nov 30, 2026 (30 days)')
        ->assertSee('Unpaid')
        ->assertSee('Not paid yet')
        ->assertSee('Allowance: ₱150.00 × 10 days. Late twice')
        ->assertSee('Back to Salary Records')
        ->assertSee(route('employees.show', $employee), false);
});

test('the page shows who prepared the record and when', function () {
    $admin = User::factory()->admin()->create();
    $preparer = User::factory()->admin()->create(['name' => 'Owner Prepared']);
    $record = SalaryRecord::factory()->create(['prepared_by' => $preparer->id]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('Prepared by')
        ->assertSee('Owner Prepared')
        ->assertSee('December 6, 2026, 12:00 PM');
});

test('a paid record shows its payment date and who received the payment', function () {
    $admin = User::factory()->admin()->create();
    $payer = User::factory()->admin()->create(['name' => 'Payer Person']);
    $record = SalaryRecord::factory()->paid()->create(['paid_by' => $payer->id]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('Paid')
        ->assertSee('December 6, 2026')
        ->assertSee('Payment recorded by')
        ->assertSee('Payer Person')
        ->assertDontSee('Not paid yet');
});

test('the services behind the commission are listed in the order they were paid', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $other = Employee::factory()->create();
    $later = salaryPageLine($employee, '2026-11-20 15:00', 250, 0, 'Manicure');
    $earlier = salaryPageLine($employee, '2026-11-05 10:00', 500, 50, 'Swedish Massage');

    // None of these count.
    salaryPageLine($employee, '2026-11-06 10:00', 400, 0, 'Cancelled Service', ServiceStatus::Cancelled);
    salaryPageLine($employee, '2026-11-07 10:00', 300, 0, 'Unpaid Service', ServiceStatus::Completed, 'unpaid');
    salaryPageLine($employee, '2026-12-02 10:00', 200, 0, 'Next Month Service');
    salaryPageLine($other, '2026-11-08 10:00', 900, 0, 'Someone Elses Service');

    $record = salaryPageRecord($employee, '2026-11-01', '2026-11-30');

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('Services behind the commission')
        ->assertSeeInOrder(['Swedish Massage', 'Manicure'])
        ->assertSee($earlier->transaction->transaction_id)
        ->assertSee($later->transaction->transaction_id)
        ->assertSee(route('transactions.show', $earlier->transaction), false)
        ->assertSee('₱450.00')
        ->assertSee('₱135.00')
        ->assertSee('₱250.00')
        ->assertSee('₱75.00')
        ->assertDontSee('Cancelled Service')
        ->assertDontSee('Unpaid Service')
        ->assertDontSee('Next Month Service')
        ->assertDontSee('Someone Elses Service')
        ->assertDontSee('do not add up');
});

test('a record with no eligible services says so', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create();

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('No completed services in transactions paid within this period.')
        ->assertSee('Commission (0 services, 30% of net)')
        ->assertDontSee('do not add up');
});

test('a warning appears when the services no longer add up to the saved commission', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $line = salaryPageLine($employee, '2026-11-05 10:00', 500);
    $record = salaryPageRecord($employee, '2026-11-01', '2026-11-30');

    $this->actingAs($admin)->get(route('salaries.show', $record))->assertDontSee('do not add up');

    // Something changed the transaction data directly, behind the application's back.
    DB::table('transaction_details')->where('id', $line->id)->update(['commission' => 999]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('do not add up to the commission saved on this record')
        ->assertSee('₱150.00')
        ->assertSee('₱999.00');
});

test('at most one hundred services are listed and the page says so', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();
    $transaction = ServiceTransaction::factory()->create(['payment_status' => 'paid', 'paid_at' => Carbon::parse('2026-11-10 10:00')]);

    TransactionDetail::factory()->count(101)->create([
        'service_transaction_id' => $transaction->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => 100,
        'discount_amount' => 0,
        'net_amount' => 100,
        'commission' => 30,
        'service_status' => ServiceStatus::Completed,
    ]);

    $record = SalaryRecord::factory()->forPeriod('2026-11-01', '2026-11-30')->create([
        'employee_id' => $employee->id,
        'total_commission' => '3030.00',
    ]);

    $this->actingAs($admin)->get(route('salaries.show', $record))
        ->assertSee('Commission (101 services, 30% of net)')
        ->assertSee('Showing the first 100 of 101 services.')
        ->assertDontSee('do not add up');
});

test('the notes are shown, or a placeholder when there are none', function () {
    $admin = User::factory()->admin()->create();
    $with = SalaryRecord::factory()->create(['notes' => 'Late twice']);

    $this->actingAs($admin)->get(route('salaries.show', $with))->assertSee('Late twice')->assertDontSee('No notes');

    $without = SalaryRecord::factory()->forPeriod('2026-10-01', '2026-10-15')->create(['employee_id' => $with->employee_id]);

    $this->actingAs($admin)->get(route('salaries.show', $without))->assertSee('No notes');
});

test('html in notes is escaped', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['notes' => '<script>alert(2)</script>']);

    $this->actingAs($admin)->get(route('salaries.show', $record))->assertDontSee('<script>alert(2)</script>', false);
});

test('an inactive employee record can still be viewed', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create(['employee_id' => Employee::factory()->inactive()->create(['full_name' => 'Gone Person'])->id]);

    $this->actingAs($admin)->get(route('salaries.show', $record))->assertOk()->assertSee('Gone Person');
});

test('viewing a record changes nothing', function () {
    $admin = User::factory()->admin()->create();
    $record = SalaryRecord::factory()->create();
    $before = $record->fresh()->toArray();

    $this->actingAs($admin)->get(route('salaries.show', $record))->assertOk();

    expect($record->fresh()->toArray())->toBe($before);
});