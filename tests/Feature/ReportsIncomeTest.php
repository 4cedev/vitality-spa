<?php

use App\Enums\ServiceStatus;
use App\Livewire\Reports\Income as IncomeReportPage;
use App\Livewire\Reports\Index as ReportsHome;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // These tests use fixed dates, so pin the clock to keep them valid on any day.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

function incService(string $name, string $category, float|int $price): Service
{
    $cat = ServiceCategory::firstOrCreate(['category_name' => $category]);

    return Service::create(['service_category_id' => $cat->id, 'service_name' => $name, 'duration' => 60, 'price' => $price]);
}

// One service line. By default it sits in a new transaction with the given payment status,
// and the amounts are calculated the same way the application calculates them.
function incLine(
    Employee $employee,
    Service $service,
    string $paidAt = '',
    float|int|string $discount = 0,
    ServiceStatus $status = ServiceStatus::Completed,
    string $payment = 'paid',
    ?ServiceTransaction $transaction = null,
    array $tx = [],
): TransactionDetail {
    $transaction ??= ServiceTransaction::factory()->create(array_merge([
        'payment_status' => $payment,
        'paid_at' => $payment === 'paid' ? Carbon::parse($paidAt) : null,
    ], $tx));

    $detail = TransactionDetail::factory()->create([
        'service_transaction_id' => $transaction->id,
        'service_id' => $service->id,
        'assigned_employee_id' => $employee->id,
        'service_price' => $service->price,
        'discount_amount' => $discount,
        'service_status' => $status,
        'net_amount' => 0,
        'commission' => 0,
    ]);

    $transaction->recalculate();

    return $detail->fresh();
}

function incPage(string $from = '2026-11-01', string $to = '2026-11-30', ?User $user = null)
{
    return Livewire::actingAs($user ?? User::factory()->admin()->create())
        ->test(IncomeReportPage::class, ['from' => $from, 'to' => $to]);
}

test('guests and front desk cannot use the income report', function () {
    Livewire::test(IncomeReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertForbidden();

    Livewire::actingAs(User::factory()->frontDesk()->create())
        ->test(IncomeReportPage::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertForbidden();
});

test('the period cannot be changed from the browser', function () {
    expect(fn () => incPage()->set('from', '2020-01-01'))->toThrow(Exception::class);
});

test('the worked example adds up', function () {
    $maria = Employee::factory()->create();
    $first = incLine($maria, incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00', 50);
    incLine($maria, incService('Foot Spa', 'Massage Services', 350), '', 0, ServiceStatus::Completed, 'paid', $first->transaction);
    incLine($maria, incService('Manicure', 'Nail Care Services', 250), '', 0, ServiceStatus::Completed, 'paid', $first->transaction);

    incPage()
        ->assertViewHas('summary', fn ($s) => $s['transactions'] === 1
            && $s['gross'] === 110000
            && $s['discount'] === 5000
            && $s['net'] === 105000
            && $s['performed'] === 3
            && $s['commission'] === 31500
            && $s['reconciles'] === true)
        ->assertSee('Completed and paid transactions')
        ->assertSee('Service sales (before discounts)')
        ->assertSee('Discounts given')
        ->assertSee('Net service income')
        ->assertSee('₱1,100.00')
        ->assertSee('₱50.00')
        ->assertSee('₱1,050.00')
        ->assertSee('₱315.00')
        ->assertDontSee('do not add up');
});

test('only paid transactions paid within the period count, and both end days are included', function () {
    $employee = Employee::factory()->create();
    $service = incService('Swedish Massage', 'Massage Services', 100);

    incLine($employee, $service, '2026-10-31 23:59:59');   // the day before
    incLine($employee, $service, '2026-11-01 00:00:00');   // the first moment
    incLine($employee, $service, '2026-11-15 12:00:00');   // inside
    incLine($employee, $service, '2026-11-30 23:59:59');   // the last moment
    incLine($employee, $service, '2026-12-01 00:00:00');   // the day after

    incPage()->assertViewHas('summary', fn ($s) => $s['transactions'] === 3 && $s['net'] === 30000);

    incPage('2026-11-30', '2026-11-30')->assertViewHas('summary', fn ($s) => $s['transactions'] === 1);
    incPage('2026-11-15', '2026-11-15')->assertViewHas('summary', fn ($s) => $s['transactions'] === 1);
});

test('unpaid transactions are not income, but the work waiting for payment is mentioned', function () {
    $employee = Employee::factory()->create();
    $service = incService('Swedish Massage', 'Massage Services', 500);

    incLine($employee, $service, '2026-11-10 10:00');
    incLine($employee, $service, '', 0, ServiceStatus::Completed, 'unpaid');

    incPage()
        ->assertViewHas('summary', fn ($s) => $s['transactions'] === 1 && $s['net'] === 50000)
        ->assertSee('₱500.00 of completed work in 1 transaction is waiting for payment right now. It counts as income once the transaction is paid.');

    incPage('2026-01-01', '2026-01-31')->assertViewHas('summary', fn ($s) => $s['net'] === 0);
});

test('cancelled and unfinished services are left out', function () {
    $employee = Employee::factory()->create();
    $first = incLine($employee, incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00');
    incLine($employee, incService('Cancelled Service', 'Massage Services', 300), '', 0, ServiceStatus::Cancelled, 'paid', $first->transaction);

    incPage()
        ->assertViewHas('summary', fn ($s) => $s['gross'] === 50000 && $s['performed'] === 1 && $s['commission'] === 15000 && $s['reconciles'])
        ->assertDontSee('Cancelled Service');
});

test('the breakdowns group the completed services by category, service and employee', function () {
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    $ana = Employee::factory()->create(['full_name' => 'Ana Reyes']);
    $massage = incService('Swedish Massage', 'Massage Services', 600);
    $manicure = incService('Manicure', 'Nail Care Services', 250);

    incLine($maria, $massage, '2026-11-05 10:00');
    incLine($maria, $massage, '2026-11-06 10:00');
    incLine($ana, $manicure, '2026-11-07 10:00', 50);

    $keys = ['name', 'performed', 'gross', 'discount', 'net', 'commission'];

    incPage()
        ->assertViewHas('categories', fn ($rows) => $rows->map(fn ($r) => Arr::only($r, $keys))->all() === [
            ['name' => 'Massage Services', 'performed' => 2, 'gross' => 120000, 'discount' => 0, 'net' => 120000, 'commission' => 36000],
            ['name' => 'Nail Care Services', 'performed' => 1, 'gross' => 25000, 'discount' => 5000, 'net' => 20000, 'commission' => 6000],
        ])
        ->assertViewHas('services', fn ($rows) => $rows->map(fn ($r) => Arr::only($r, ['code', 'name', 'category', 'performed', 'net']))->all() === [
            ['code' => 'S-001', 'name' => 'Swedish Massage', 'category' => 'Massage Services', 'performed' => 2, 'net' => 120000],
            ['code' => 'S-002', 'name' => 'Manicure', 'category' => 'Nail Care Services', 'performed' => 1, 'net' => 20000],
        ])
        ->assertViewHas('employees', fn ($rows) => $rows->map(fn ($r) => Arr::only($r, ['code', 'name', 'performed', 'net', 'commission']))->all() === [
            ['code' => 'EMP-001', 'name' => 'Maria Santos', 'performed' => 2, 'net' => 120000, 'commission' => 36000],
            ['code' => 'EMP-002', 'name' => 'Ana Reyes', 'performed' => 1, 'net' => 20000, 'commission' => 6000],
        ])
        ->assertSee('By service category')
        ->assertSee('By service')
        ->assertSee('By employee')
        ->assertSee('Massage Services')
        ->assertSee('Swedish Massage')
        ->assertSee('(S-001)')
        ->assertSee('Maria Santos')
        ->assertSee('(EMP-001)')
        ->assertSee('Total');
});

test('every breakdown adds up to the summary', function () {
    $maria = Employee::factory()->create();
    $ana = Employee::factory()->create();

    incLine($maria, incService('Swedish Massage', 'Massage Services', 600), '2026-11-05 10:00', 100);
    incLine($ana, incService('Manicure', 'Nail Care Services', 250), '2026-11-07 10:00');
    incLine($ana, incService('Foot Spa', 'Massage Services', 350), '2026-11-09 10:00', 50);

    $page = incPage()->assertViewHas('summary', fn ($s) => $s['reconciles'] === true);
    $summary = $page->viewData('summary');

    foreach (['categories', 'services', 'employees'] as $group) {
        $rows = $page->viewData($group);

        expect($rows->sum('net'))->toBe($summary['net'])
            ->and($rows->sum('performed'))->toBe($summary['performed'])
            ->and($rows->sum('commission'))->toBe($summary['commission']);
    }

    expect($page->viewData('categories')->sum('gross'))->toBe($summary['gross'])
        ->and($page->viewData('categories')->sum('discount'))->toBe($summary['discount']);
});

test('the transaction details show the date, customer and totals', function () {
    $maria = Employee::factory()->create();
    incLine($maria, incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 14:30', 50, tx: [
        'primary_customer_name' => 'Lara Mendoza',
        'number_of_customers' => 3,
    ]);

    incPage()
        ->assertSee('Details')
        ->assertSee('ST-0001')
        ->assertSee(route('transactions.show', ServiceTransaction::first()), false)
        ->assertSee('Nov 10, 2026')
        ->assertSee('2:30 PM')
        ->assertSee('Lara Mendoza')
        ->assertSee('Walk-in')
        ->assertSee('₱500.00')
        ->assertSee('₱50.00')
        ->assertSee('₱450.00');
});

test('the service lines show each completed service with its employee and commission', function () {
    $maria = Employee::factory()->create(['full_name' => 'Maria Santos']);
    incLine($maria, incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 14:30', 50, tx: ['primary_customer_name' => 'Lara Mendoza']);

    incPage()
        ->call('setDetail', 'services')
        ->assertSet('detail', 'services')
        ->assertSee('Swedish Massage')
        ->assertSee('(S-001)')
        ->assertSee('Massage Services')
        ->assertSee('Maria Santos')
        ->assertSee('Lara Mendoza')
        ->assertSee('₱500.00')
        ->assertSee('₱450.00')
        ->assertSee('₱135.00')
        ->call('setDetail', 'transactions')
        ->assertSee('Customers');
});

test('an unknown details view is ignored', function () {
    incLine(Employee::factory()->create(), incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00');

    incPage()->call('setDetail', 'nonsense')->assertSet('detail', 'transactions');
});

test('the details are paginated fifteen per page, newest payment first', function () {
    $employee = Employee::factory()->create();
    $service = incService('Swedish Massage', 'Massage Services', 100);

    foreach (range(1, 16) as $day) {
        incLine($employee, $service, Carbon::parse('2026-11-01 10:00')->addDays($day - 1)->toDateTimeString());
    }

    incPage()
        ->assertSee('ST-0016')
        ->assertSee('ST-0002')
        ->assertDontSee('ST-0001')
        ->call('gotoPage', 2)
        ->assertSee('ST-0001')
        ->assertDontSee('ST-0016')
        ->call('setDetail', 'services')
        ->assertSee('ST-0016')
        ->assertDontSee('ST-0001');
});

test('an empty period shows zeros and a friendly message', function () {
    incPage()
        ->assertViewHas('summary', fn ($s) => $s['transactions'] === 0 && $s['net'] === 0 && $s['reconciles'])
        ->assertSee('No paid transactions in this period')
        ->assertSee('₱0.00')
        ->assertDontSee('By service category');
});

test('a period that is not valid shows a message instead of results', function () {
    incPage('2026-11-30', '2026-11-01')
        ->assertViewHas('summary', null)
        ->assertSee('Choose a valid period to see this report.')
        ->assertDontSee('Net service income');
});

test('a warning appears when the services do not add up to the transactions', function () {
    $line = incLine(Employee::factory()->create(), incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00');

    incPage()->assertDontSee('do not add up');

    // Something changed the data directly, behind the application's back.
    DB::table('transaction_details')->where('id', $line->id)->update(['net_amount' => 1]);

    incPage()
        ->assertViewHas('summary', fn ($s) => $s['reconciles'] === false)
        ->assertSee('do not add up to the transaction totals');
});

test('income agrees with an independent calculation from the paid transactions', function () {
    $employee = Employee::factory()->create();

    foreach ([[500, 50], [350, 0], [1200, 200], [33.35, 0]] as $i => [$price, $discount]) {
        incLine($employee, incService("Service {$i}", 'Massage Services', $price), '2026-11-'.(10 + $i).' 10:00', $discount);
    }

    $expected = ServiceTransaction::query()->paid()->get()->sum(fn ($t) => Money::cents($t->net_amount));

    expect($expected)->toBe(183335);

    incPage()->assertViewHas('summary', fn ($s) => $s['net'] === $expected && $s['transactions'] === 4 && $s['reconciles']);
});

test('the paid between scope matches the report period', function () {
    $employee = Employee::factory()->create();
    $service = incService('Swedish Massage', 'Massage Services', 100);

    incLine($employee, $service, '2026-10-31 23:59:59');
    incLine($employee, $service, '2026-11-01 00:00:00');
    incLine($employee, $service, '2026-11-30 23:59:59');
    incLine($employee, $service, '2026-12-01 00:00:00');
    incLine($employee, $service, '', 0, ServiceStatus::Completed, 'unpaid');

    expect(ServiceTransaction::paidBetween('2026-11-01', '2026-11-30')->count())->toBe(2)
        ->and(ServiceTransaction::paid()->count())->toBe(4)
        ->and(ServiceTransaction::paidBetween('2026-11-15', '2026-11-15')->count())->toBe(0);
});

test('money is shown with the peso sign, thousands separators and two decimals', function () {
    incLine(Employee::factory()->create(), incService('Hilot', 'Massage Services', 1234567.5), '2026-11-10 10:00');

    incPage()->assertSee('₱1,234,567.50');
});

test('html in customer names is escaped', function () {
    incLine(Employee::factory()->create(), incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00', tx: [
        'primary_customer_name' => '<script>alert(1)</script>',
    ]);

    incPage()->assertDontSee('<script>alert(1)</script>', false);
});

test('the reports page shows the income report for the selected period', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create();

    incLine($employee, incService('Swedish Massage', 'Massage Services', 500), '2026-12-03 10:00');   // this month, not today
    incLine($employee, incService('Foot Spa', 'Massage Services', 350), '2026-12-06 09:00');           // today

    $page = Livewire::actingAs($admin)->test(ReportsHome::class)
        ->assertSee('Net service income')
        ->assertSee('₱850.00');

    $page->call('setPreset', 'today')->assertSee('₱350.00')->assertDontSee('₱850.00');

    $page->call('setPreset', 'custom')
        ->set('dateFrom', '2026-12-03')
        ->assertSee('₱850.00');

    $page->set('dateTo', '2026-12-02')
        ->assertSee('The start date cannot be after the end date.')
        ->assertDontSee('Net service income');
});

test('the reports page shows the income report from the page address', function () {
    $admin = User::factory()->admin()->create();
    incLine(Employee::factory()->create(), incService('Swedish Massage', 'Massage Services', 500), '2026-11-10 10:00');

    $this->actingAs($admin)->get('/reports?preset=custom&from=2026-11-01&to=2026-11-30')
        ->assertOk()
        ->assertSee('Showing Nov 1, 2026 to Nov 30, 2026 (30 days)')
        ->assertSee('Net service income')
        ->assertSee('₱500.00');
});

test('the income tab runs the same number of queries however much data is in the period', function () {
    $admin = User::factory()->admin()->create();

    $countQueries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/reports?preset=custom&from=2026-11-01&to=2026-11-30')->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };

    foreach (range(1, 3) as $i) {
        incLine(Employee::factory()->create(), incService("Small {$i}", 'Massage Services', 100), '2026-11-1'.$i.' 10:00');
    }

    $small = $countQueries();

    foreach (range(1, 9) as $i) {
        incLine(Employee::factory()->create(), incService("Large {$i}", "Category {$i}", 100), '2026-11-2'.$i.' 10:00');
    }

    expect($countQueries())->toBe($small);
});