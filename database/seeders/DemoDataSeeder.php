<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\SalaryRecord;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Support\SalaryCalculator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Sample data for demonstrations. Run it by name:
 *   php artisan db:seed --class=DemoDataSeeder
 * It refuses to run in production, or when employees or transactions already exist.
 */
class DemoDataSeeder extends Seeder
{
    private const CUSTOMERS = [
        'Rick Farvo', 'Ace Pepito', 'Jimson Lerog', 'Andeth Leech', 'Lara Mendoza', 'Paolo Ramos',
        'Grace Villanueva', 'Mark Tan', 'Joy Fernandez', 'Carlo Bautista', 'Nina Salazar', 'Ben Aquino',
        'Tess Navarro', 'Dennis Lim', 'Faith Ocampo', 'Ruel Santos', 'Mia Domingo', 'Joel Castillo',
        'Hazel Pineda', 'Ian Soriano',
    ];

    private User $owner;

    private User $desk;

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('Demo data cannot be added in production.');

            return;
        }

        if (Employee::query()->exists() || ServiceTransaction::query()->exists()) {
            $this->command->error('The database already has employees or transactions, so no demo data was added.');

            return;
        }

        DB::transaction(function () {
            $this->users();
            Auth::login($this->owner);

            $services = $this->services();
            $employees = $this->employees();

            $this->pastTransactions($services, $employees);
            $this->todaysActivity($services, $employees);
            $this->expenses();
            $this->salaries($employees);
        });

        $this->command->info('Demo data added.');
        $this->command->line('Front Desk login: frontdesk@demo.test / Demo@12345');
    }

    private function users(): void
    {
        $this->owner = User::query()->where('role', 'admin')->first()
            ?? User::factory()->admin()->create([
                'name' => 'Demo Owner',
                'email' => 'owner@demo.test',
                'password' => Hash::make('Demo@12345'),
            ]);

        $this->desk = User::query()->where('email', 'frontdesk@demo.test')->first()
            ?? User::factory()->frontDesk()->create([
                'name' => 'Demo Front Desk',
                'email' => 'frontdesk@demo.test',
                'password' => Hash::make('Demo@12345'),
            ]);
    }

    /**
     * @return array<int, Service>
     */
    private function services(): array
    {
        $massage = ServiceCategory::firstOrCreate(['category_name' => 'Massage Services']);
        $nails = ServiceCategory::firstOrCreate(['category_name' => 'Nail Care Services']);
        $facial = ServiceCategory::firstOrCreate(['category_name' => 'Facial Services']);

        $make = fn (ServiceCategory $category, string $name, int $minutes, int $price) => Service::create([
            'service_category_id' => $category->id,
            'service_name' => $name,
            'duration' => $minutes,
            'price' => $price,
        ]);

        return [
            $make($massage, 'Signature Massage', 60, 700),
            $make($massage, 'Swedish Massage', 120, 1000),
            $make($massage, 'Foot Spa', 60, 450),
            $make($nails, 'Manicure', 30, 250),
            $make($nails, 'Pedicure', 45, 300),
            $make($facial, 'Basic Facial', 60, 800),
        ];
    }

    /**
     * @return array<int, Employee>
     */
    private function employees(): array
    {
        $make = fn (string $name, string $title) => Employee::factory()->create(['full_name' => $name, 'job_title' => $title]);

        $team = [
            $make('Maria Santos', 'Massage Therapist'),
            $make('Ana Reyes', 'Massage Therapist'),
            $make('Rosa Cruz', 'Nail Technician'),
            $make('Liza Gomez', 'Esthetician'),
        ];

        Employee::factory()->inactive()->create(['full_name' => 'Jun Dela Cruz', 'job_title' => 'Massage Therapist']);

        return $team;
    }

    /**
     * One customer visit with its services. Each line is [service, employee or null, discount, status].
     * A paid visit has every service finished before the payment time.
     *
     * @param  array<int, array{0: Service, 1: ?Employee, 2: int, 3: string}>  $lines
     */
    private function visit(string $customer, int $people, $recordedAt, array $lines, $paidAt = null, array $extra = []): ServiceTransaction
    {
        $transaction = ServiceTransaction::factory()->create(array_merge([
            'transacted_at' => $recordedAt,
            'primary_customer_name' => $customer,
            'number_of_customers' => $people,
            'created_by' => $this->desk->id,
            'payment_status' => $paidAt ? 'paid' : 'unpaid',
            'paid_at' => $paidAt,
            'paid_by' => $paidAt ? $this->desk->id : null,
        ], $extra));

        foreach ($lines as [$service, $employee, $discount, $status]) {
            $started = null;
            $ended = null;

            if ($status === 'completed') {
                $started = $recordedAt->addMinutes(10);
                $ended = $started->addMinutes($service->duration);
            }

            TransactionDetail::factory()->create([
                'service_transaction_id' => $transaction->id,
                'service_id' => $service->id,
                'assigned_employee_id' => $employee?->id,
                'duration' => $service->duration,
                'service_price' => $service->price,
                'discount_amount' => $discount,
                'service_status' => $status,
                'started_at' => $started,
                'ended_at' => $ended,
                'net_amount' => 0,
                'commission' => 0,
            ]);
        }

        // Works out the amounts and commissions the same way the application does.
        $transaction->recalculate();

        return $transaction;
    }

    private function pastTransactions(array $services, array $employees): void
    {
        foreach (range(45, 1) as $i) {
            $day = now()->subDays($i)->setTime(9 + ($i % 4) * 2, 10 + ($i % 3) * 15);
            $lines = [[$services[$i % 6], $employees[$i % 4], $i % 6 === 0 ? 50 : 0, 'completed']];

            if ($i % 3 === 0) {
                $lines[] = [$services[($i + 2) % 6], $employees[($i + 1) % 4], 0, 'completed'];
            }

            // Two recent visits are finished but not paid yet.
            $unpaid = in_array($i, [1, 5], true);
            $paidAt = $unpaid ? null : $day->addMinutes(200);

            $this->visit(self::CUSTOMERS[$i % 20], 1 + $i % 3, $day, $lines, $paidAt);
        }
    }

    private function todaysActivity(array $services, array $employees): void
    {
        [$maria, $ana, $rosa, $liza] = $employees;
        [$signature, $swedish, $foot, $manicure, $pedicure, $facial] = $services;
        $now = now();

        // Paid earlier today.
        $this->visit('Jimson Lerog', 2, $now->subHours(5), [[$signature, $maria, 0, 'completed'], [$foot, $ana, 0, 'completed']], $now->subHours(3));

        // Finished and ready for payment.
        $this->visit('Andeth Leech', 1, $now->subHours(4), [[$manicure, $rosa, 0, 'completed']]);

        // Being performed now: one on time, one past its expected time.
        $this->running('Lara Mendoza', $now->subMinutes(45), $swedish, $liza, $now->subMinutes(20));
        $this->running('Paolo Ramos', $now->subMinutes(100), $signature, $maria, $now->subMinutes(80));

        // Waiting to start, with nobody assigned yet.
        $this->visit('Grace Villanueva', 1, $now->subMinutes(10), [[$facial, null, 0, 'pending']]);

        // An appointment later today.
        $this->visit('Mark Tan', 2, $now->subMinutes(30), [[$pedicure, $rosa, 0, 'pending'], [$manicure, $rosa, 0, 'pending']], null, [
            'transaction_type' => 'appointment',
            'scheduled_at' => $now->addHours(3),
        ]);
    }

    private function running(string $customer, $recordedAt, Service $service, Employee $employee, $startedAt): void
    {
        $transaction = $this->visit($customer, 1, $recordedAt, [[$service, $employee, 0, 'pending']]);

        $transaction->details()->update(['service_status' => 'in_progress', 'started_at' => $startedAt]);
        $transaction->recalculate();
    }

    private function expenses(): void
    {
        // [days ago it was spent, category, description, amount, days until paid (null = unpaid)]
        $rows = [
            [40, 'laundry', 'Towels and robes laundry', 1200.50, 1],
            [33, 'utilities', 'Electricity bill', 6500, 3],
            [30, 'rent', 'Monthly rent', 15000, 0],
            [25, 'supplies', 'Massage oil and lotion', 2350.75, 2],
            [18, 'repairs_maintenance', 'Aircon cleaning', 1800, 1],
            [12, 'laundry', 'Linen laundry', 1350, 0],
            [9, 'marketing', 'Facebook page promotion', 1000, 0],
            [6, 'transportation', 'Home service transport', 450, 0],
            [4, 'supplies', 'Disposable slippers and sheets', 980, null],
            [3, 'utilities', 'Water bill', 7200, null],
            [1, 'laundry', 'Weekend laundry', 800, 1],
            [0, 'other', 'Cleaning materials', 300, null],
        ];

        foreach ($rows as [$daysAgo, $category, $description, $amount, $paidAfter]) {
            $spent = now()->subDays($daysAgo)->startOfDay();
            $paidOn = $paidAfter === null ? null : min($spent->addDays($paidAfter), now()->startOfDay());

            Expense::factory()->create([
                'expense_date' => $spent->format('Y-m-d'),
                'category' => $category,
                'description' => $description,
                'amount' => $amount,
                'payment_status' => $paidOn ? 'paid' : 'unpaid',
                'payment_date' => $paidOn?->format('Y-m-d'),
                'recorded_by' => $this->owner->id,
            ]);
        }
    }

    private function salaries(array $employees): void
    {
        $month = now()->subMonthNoOverflow()->startOfMonth();
        $halves = [
            [$month, $month->addDays(14)],
            [$month->addDays(15), $month->endOfMonth()],
        ];
        $paidOn = now()->startOfMonth()->format('Y-m-d');

        // Rosa is paid by commission only.
        $basics = [5000, 5000, 0, 4500];

        foreach ($employees as $index => $employee) {
            foreach ($halves as $half => [$start, $end]) {
                $calc = SalaryCalculator::calculate(
                    $employee, $start->format('Y-m-d'), $end->format('Y-m-d'),
                    $basics[$index], $index === 1 && $half === 0 ? 200 : 0, 150, $half === 0 ? 10 : 0,
                );

                $record = SalaryRecord::factory()->create(array_merge($calc->toRecordAttributes(), [
                    'prepared_by' => $this->owner->id,
                    'notes' => $calc->allowanceCents > 0 ? SalaryRecord::allowanceNote($calc->dailyAllowanceCents, $calc->allowanceDays) : null,
                ]));

                // The first half of last month is already paid. The second half is not.
                if ($half === 0) {
                    $record->forceFill(['payment_status' => 'paid', 'payment_date' => $paidOn, 'paid_by' => $this->owner->id])->save();
                }
            }
        }
    }
}