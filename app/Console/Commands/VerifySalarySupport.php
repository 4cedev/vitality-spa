<?php

namespace App\Console\Commands;

use App\Models\SalaryRecord;
use App\Support\Money;
use App\Support\SalaryCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VerifySalarySupport extends Command
{
    protected $signature = 'salary:verify';

    protected $description = 'Check that salary records are consistent with each other and with the transactions (read-only)';

    private int $problems = 0;

    private function ok(string $text): void
    {
        $this->line("  ✓ {$text}");
    }

    private function problem(string $text): void
    {
        $this->line("  ✗ {$text}", 'error');
        $this->problems++;
    }

    public function handle(): int
    {
        $this->line('Timezone: '.config('app.timezone'));
        $this->newLine();

        $this->checkStructure();
        $this->checkIdentifiers();
        $this->checkRules();
        $this->checkAgainstTransactions();
        $this->showSummary();

        $this->newLine();

        if ($this->problems > 0) {
            $this->line("{$this->problems} problem(s) found.", 'error');

            return self::FAILURE;
        }

        $this->info('The salary records are consistent with the transactions and ready for reporting.');

        return self::SUCCESS;
    }

    private function checkStructure(): void
    {
        $this->line('Structure of the salary_records table');

        // column => must it allow empty values?
        $expected = [
            'salary_id' => false,
            'employee_id' => false,
            'pay_period_start' => false,
            'pay_period_end' => false,
            'basic_salary' => false,
            'total_commission' => false,
            'allowance' => false,
            'deductions' => false,
            'net_salary' => false,
            'payment_status' => false,
            'payment_date' => true,
            'prepared_by' => false,
            'paid_by' => true,
            'deleted_at' => true,
            'deleted_by' => true,
        ];

        $columns = collect(Schema::getColumns('salary_records'))->keyBy('name');

        foreach ($expected as $name => $nullable) {
            $column = $columns->get($name);

            if (! $column) {
                $this->problem("{$name} is missing");
            } elseif ((bool) $column['nullable'] !== $nullable) {
                $this->problem("{$name} should ".($nullable ? 'allow' : 'not allow').' empty values');
            } else {
                $this->ok($name);
            }
        }

        foreach (['pay_period_start', 'pay_period_end', 'payment_date'] as $name) {
            ($columns->get($name)['type_name'] ?? '') === 'date'
                ? $this->ok("{$name} is a plain date")
                : $this->problem("{$name} should be a plain date");
        }

        $indexes = collect(Schema::getIndexes('salary_records'));

        $indexes->contains(fn ($index) => $index['columns'] === ['salary_id'] && $index['unique'])
            ? $this->ok('salary_id is unique')
            : $this->problem('salary_id is not a unique index');

        $targets = collect(Schema::getForeignKeys('salary_records'))
            ->mapWithKeys(fn ($foreignKey) => [$foreignKey['columns'][0] => $foreignKey['foreign_table']]);

        foreach (['employee_id' => 'employees', 'prepared_by' => 'users', 'paid_by' => 'users', 'deleted_by' => 'users'] as $column => $table) {
            $targets->get($column) === $table ? $this->ok("{$column} links to {$table}") : $this->problem("{$column} should link to {$table}");
        }

        collect(Schema::getIndexes('service_transactions'))->contains(fn ($index) => $index['columns'] === ['paid_at'])
            ? $this->ok('service_transactions.paid_at is indexed for commission queries')
            : $this->problem('service_transactions.paid_at is not indexed');

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $names = collect(DB::select(
                "select constraint_name as name from information_schema.table_constraints where table_schema = ? and table_name = 'salary_records' and constraint_type = 'CHECK'",
                [DB::getDatabaseName()]
            ))->pluck('name');

            foreach (['salary_records_period_order', 'salary_records_net_matches', 'salary_records_payment_consistent'] as $check) {
                $names->contains($check) ? $this->ok("MySQL check {$check}") : $this->problem("MySQL check {$check} is missing");
            }
        }

        $this->newLine();
    }

    private function checkIdentifiers(): void
    {
        $this->line('Salary identifiers (deleted records included)');

        $ids = SalaryRecord::withTrashed()->orderBy('id')->pluck('salary_id')->values();

        $malformed = $ids->reject(fn ($id) => preg_match('/^SAL-\d{4,}$/', (string) $id))->count();

        if ($malformed > 0) {
            $this->problem("Salary IDs that are not in the SAL-0001 format: {$malformed}");
        } else {
            $this->ok('Every salary ID is in the SAL-0001 format');

            $mismatch = $ids->search(fn ($id, $index) => (int) substr($id, strlen(SalaryRecord::ID_PREFIX)) !== $index + 1);

            if ($mismatch === false) {
                $this->ok('Salary numbers are continuous, so none was reused or removed');
            } else {
                $expected = SalaryRecord::ID_PREFIX.str_pad((string) ($mismatch + 1), SalaryRecord::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
                $this->problem("Salary numbers are not continuous: expected {$expected} but found {$ids[$mismatch]}. A record may have been removed directly from the database.");
            }
        }

        $this->newLine();
    }

    private function checkRules(): void
    {
        $this->line('Business rules');

        $today = now()->format('Y-m-d');
        $all = fn () => SalaryRecord::withTrashed();

        $checks = [
            'Paid records with no payment date' => $all()->paid()->whereNull('payment_date'),
            'Paid records with no record of who paid' => $all()->paid()->whereNull('paid_by'),
            'Unpaid records that have a payment date or a payer' => $all()->unpaid()->where(fn ($query) => $query->whereNotNull('payment_date')->orWhereNotNull('paid_by')),
            'Payments dated in the future' => $all()->where('payment_date', '>', $today),
            'Payments dated before the pay period starts' => $all()->whereColumn('payment_date', '<', 'pay_period_start'),
            'Pay periods that end before they start' => $all()->whereColumn('pay_period_end', '<', 'pay_period_start'),
            'Deleted records that were already paid' => SalaryRecord::onlyTrashed()->paid(),
            'Deleted records with no record of who deleted them' => SalaryRecord::onlyTrashed()->whereNull('deleted_by'),
            'Records that name a deleter but are not deleted' => SalaryRecord::query()->whereNotNull('deleted_by'),
        ];

        foreach ($checks as $label => $query) {
            $count = $query->count();

            $count === 0 ? $this->ok("{$label}: none") : $this->problem("{$label}: {$count}");
        }

        // The net salary is basic + commission + allowance - deductions, to the centavo.
        $badNet = 0;
        $overlaps = 0;

        foreach (SalaryRecord::query()->orderBy('id')->cursor() as $record) {
            $expectedNet = Money::cents($record->basic_salary) + Money::cents($record->total_commission)
                + Money::cents($record->allowance) - Money::cents($record->deductions);

            if ($expectedNet !== Money::cents($record->net_salary) || $expectedNet < 0) {
                $badNet++;
            }

            // Counted once per pair, from the later record.
            $overlaps += SalaryRecord::query()
                ->where('employee_id', $record->employee_id)
                ->where('id', '<', $record->id)
                ->overlapping($record->pay_period_start, $record->pay_period_end)
                ->count();
        }

        $badNet === 0 ? $this->ok('Net salary equals basic + commission + allowance − deductions: all records') : $this->problem("Records whose net salary does not add up: {$badNet}");
        $overlaps === 0 ? $this->ok('Pay periods of the same employee that overlap: none') : $this->problem("Overlapping pay periods of the same employee: {$overlaps}");

        $this->newLine();
    }

    private function checkAgainstTransactions(): void
    {
        $this->line('Commission against the paid transactions');

        $differences = [];
        $inconsistent = 0;

        foreach (SalaryRecord::query()->orderBy('id')->cursor() as $record) {
            try {
                $calc = SalaryCalculator::calculate($record->employee_id, $record->pay_period_start, $record->pay_period_end, 0);
            } catch (\DomainException) {
                $differences[] = "{$record->salary_id} (invalid pay period)";

                continue;
            }

            if (! $calc->isConsistent()) {
                $inconsistent++;
            }

            if ($calc->commissionCents !== Money::cents($record->total_commission)) {
                $differences[] = $record->salary_id;
            }
        }

        if ($differences === []) {
            $this->ok('Every record\'s commission equals the commission of the paid transactions in its period');
        } else {
            $this->problem('Records whose commission no longer matches the paid transactions: '.implode(', ', $differences));
        }

        $inconsistent === 0
            ? $this->ok('Every service commission in those periods is 30% of its net amount')
            : $this->problem("Records covering services whose commission is not 30% of the net amount: {$inconsistent}");

        $this->newLine();
    }

    private function showSummary(): void
    {
        $this->line('Summary');

        $unpaid = SalaryRecord::query()->unpaid()->count();
        $paid = SalaryRecord::query()->paid()->count();

        $this->line("  Salary records: ".($unpaid + $paid)." ({$paid} paid, {$unpaid} unpaid, ".SalaryRecord::onlyTrashed()->count().' deleted and hidden)');

        $cents = fn ($query) => (int) round((float) $query->toBase()->selectRaw('COALESCE(SUM(ROUND(net_salary * 100)), 0) as cents')->value('cents'));

        $this->line('  Still to pay: ₱'.number_format($cents(SalaryRecord::query()->unpaid()) / 100, 2));
        $this->line('  Already paid: ₱'.number_format($cents(SalaryRecord::query()->paid()) / 100, 2));
    }
}