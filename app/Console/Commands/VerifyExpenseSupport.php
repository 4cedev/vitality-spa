<?php

namespace App\Console\Commands;

use App\Models\Expense;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VerifyExpenseSupport extends Command
{
    protected $signature = 'expenses:verify';

    protected $description = 'Check that the expenses data is consistent and ready for reporting (read-only)';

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
        $this->showSummary();

        $this->newLine();

        if ($this->problems > 0) {
            $this->line("{$this->problems} problem(s) found.", 'error');

            return self::FAILURE;
        }

        $this->info('The expenses data is consistent and ready for reporting.');

        return self::SUCCESS;
    }

    private function checkStructure(): void
    {
        $this->line('Structure of the expenses table');

        // column => must it allow empty values?
        $expected = [
            'expense_id' => false,
            'expense_date' => false,
            'description' => false,
            'category' => false,
            'amount' => false,
            'payment_status' => false,
            'payment_date' => true,
            'recorded_by' => false,
            'deleted_at' => true,
            'deleted_by' => true,
        ];

        $columns = collect(Schema::getColumns('expenses'))->keyBy('name');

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

        foreach (['expense_date', 'payment_date'] as $name) {
            ($columns->get($name)['type_name'] ?? '') === 'date'
                ? $this->ok("{$name} is a plain date")
                : $this->problem("{$name} should be a plain date, so reports are not shifted by time zones");
        }

        $type = strtolower($columns->get('amount')['type'] ?? '');
        $decimal = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? str_starts_with($type, 'decimal(10,2)')
            : (str_contains($type, 'decimal') || str_contains($type, 'numeric'));

        $decimal
            ? $this->ok('amount is an exact decimal')
            : $this->problem("amount should be DECIMAL(10,2) (found '{$type}')");

        $indexes = collect(Schema::getIndexes('expenses'));
        $hasIndex = fn (array $columns, bool $unique = false) => $indexes->contains(
            fn ($index) => $index['columns'] === $columns && (! $unique || $index['unique'])
        );

        $hasIndex(['expense_id'], true) ? $this->ok('expense_id is unique') : $this->problem('expense_id is not a unique index');

        foreach (['expense_date', 'category', 'payment_status', 'payment_date'] as $name) {
            $hasIndex([$name]) ? $this->ok("{$name} is indexed for reports") : $this->problem("{$name} is not indexed");
        }

        $targets = collect(Schema::getForeignKeys('expenses'))
            ->mapWithKeys(fn ($foreignKey) => [$foreignKey['columns'][0] => $foreignKey['foreign_table']]);

        foreach (['recorded_by', 'deleted_by'] as $name) {
            $targets->get($name) === 'users'
                ? $this->ok("{$name} links to users")
                : $this->problem("{$name} should link to users");
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $names = collect(DB::select(
                "select constraint_name as name from information_schema.table_constraints where table_schema = ? and table_name = 'expenses' and constraint_type = 'CHECK'",
                [DB::getDatabaseName()]
            ))->pluck('name');

            foreach (['expenses_amount_positive', 'expenses_payment_consistent'] as $check) {
                $names->contains($check) ? $this->ok("MySQL check {$check}") : $this->problem("MySQL check {$check} is missing");
            }
        }

        $this->newLine();
    }

    private function checkIdentifiers(): void
    {
        $this->line('Expense identifiers (deleted expenses included)');

        $ids = Expense::withTrashed()->orderBy('id')->pluck('expense_id')->values();

        $malformed = $ids->reject(fn ($id) => preg_match('/^EXP-\d{4,}$/', (string) $id))->count();

        if ($malformed > 0) {
            $this->problem("Expense IDs that are not in the EXP-0001 format: {$malformed}");
        } else {
            $this->ok('Every expense ID is in the EXP-0001 format');

            $mismatch = $ids->search(fn ($id, $index) => (int) substr($id, strlen(Expense::ID_PREFIX)) !== $index + 1);

            if ($mismatch === false) {
                $this->ok('Expense numbers are continuous, so none was reused or removed');
            } else {
                $expected = Expense::ID_PREFIX.str_pad((string) ($mismatch + 1), Expense::ID_MIN_DIGITS, '0', STR_PAD_LEFT);
                $this->problem("Expense numbers are not continuous: expected {$expected} but found {$ids[$mismatch]}. A record may have been removed directly from the database.");
            }
        }

        $this->newLine();
    }

    private function checkRules(): void
    {
        $this->line('Business rules');

        $today = now()->format('Y-m-d');

        $checks = [
            'Paid expenses with no payment date' => Expense::withTrashed()->paid()->whereNull('payment_date'),
            'Unpaid expenses that have a payment date' => Expense::withTrashed()->unpaid()->whereNotNull('payment_date'),
            'Payments dated before the expense date' => Expense::withTrashed()->whereColumn('payment_date', '<', 'expense_date'),
            'Expenses dated in the future' => Expense::withTrashed()->where('expense_date', '>', $today),
            'Payments dated in the future' => Expense::withTrashed()->where('payment_date', '>', $today),
            'Expenses with an amount of zero or less' => Expense::withTrashed()->where('amount', '<=', 0),
            'Deleted expenses that were already paid' => Expense::onlyTrashed()->paid(),
            'Deleted expenses with no record of who deleted them' => Expense::onlyTrashed()->whereNull('deleted_by'),
            'Expenses that name a deleter but are not deleted' => Expense::query()->whereNotNull('deleted_by'),
        ];

        foreach ($checks as $label => $query) {
            $count = $query->count();

            $count === 0 ? $this->ok("{$label}: none") : $this->problem("{$label}: {$count}");
        }

        $this->newLine();
    }

    private function showSummary(): void
    {
        $this->line('Summary');

        $live = Expense::query()->count();

        $this->line("  Expenses: {$live} (".Expense::query()->paid()->count().' paid, '
            .Expense::query()->unpaid()->count().' unpaid, '.Expense::onlyTrashed()->count().' deleted and hidden)');

        $this->line('  Total amount: ₱'.number_format(Expense::sumCents(Expense::query()) / 100, 2));

        if ($live > 0) {
            $this->line('  Expense dates: '.Expense::query()->min('expense_date').' to '.Expense::query()->max('expense_date'));
        }
    }
}