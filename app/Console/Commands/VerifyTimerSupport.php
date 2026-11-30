<?php

namespace App\Console\Commands;

use App\Enums\ServiceStatus;
use App\Models\TransactionDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use App\Models\ServiceTransaction;

class VerifyTimerSupport extends Command
{
    protected $signature = 'timer:verify';

    protected $description = 'Check that the database and models support the session timer (read-only)';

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

        $this->checkColumns();
        $this->checkIndexAndKeys();
        $this->checkTransitions();
        $this->checkData();

        $this->newLine();

        if ($this->problems > 0) {
            $this->line("{$this->problems} problem(s) found.", 'error');

            return self::FAILURE;
        }

        $this->info('The database and models support the session timer.');

        return self::SUCCESS;
    }

    private function checkColumns(): void
    {
        $this->line('Columns on transaction_details');

        // column => must it allow empty values?
        $expected = [
            'service_transaction_id' => false,
            'service_id' => false,
            'assigned_employee_id' => true,
            'duration' => true,
            'service_status' => false,
            'started_at' => true,
            'ended_at' => true,
        ];

        $columns = collect(Schema::getColumns('transaction_details'))->keyBy('name');

        foreach ($expected as $name => $nullable) {
            $column = $columns->get($name);

            if (! $column) {
                $this->fail("{$name} is missing");
            } elseif ((bool) $column['nullable'] !== $nullable) {
                $this->fail("{$name} should ".($nullable ? 'allow' : 'not allow').' empty values');
            } else {
                $this->ok($name);
            }
        }

        foreach (['started_at', 'ended_at'] as $name) {
            $type = $columns->get($name)['type_name'] ?? '';

            if (! in_array($type, ['datetime', 'timestamp'], true)) {
                $this->fail("{$name} should store a date and time (found '{$type}')");
            }
        }

        $this->newLine();
    }

    private function checkIndexAndKeys(): void
    {
        $this->line('Index and relationships');

        $indexed = collect(Schema::getIndexes('transaction_details'))
            ->contains(fn ($index) => $index['columns'] === ['service_status']);

        $indexed ? $this->ok('service_status is indexed') : $this->fail('service_status is not indexed');

        $targets = collect(Schema::getForeignKeys('transaction_details'))
            ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']]);

        foreach (['service_transaction_id' => 'service_transactions', 'service_id' => 'services', 'assigned_employee_id' => 'employees'] as $column => $table) {
            $targets->get($column) === $table
                ? $this->ok("{$column} links to {$table}")
                : $this->fail("{$column} should link to {$table}");
        }

        $this->newLine();
    }

    private function checkTransitions(): void
    {
        $this->line('Status transitions');

        $plan = [
            'pending' => ['cancelled', 'in_progress'],
            'in_progress' => ['cancelled', 'completed'],
            'completed' => [],
            'cancelled' => [],
        ];

        foreach (ServiceStatus::cases() as $status) {
            $actual = collect($status->allowedNext())->map->value->sort()->values()->all();

            $actual === $plan[$status->value]
                ? $this->ok($status->label().' → '.(implode(', ', $actual) ?: 'final'))
                : $this->fail($status->label().' has unexpected transitions');
        }

        $this->newLine();
    }

    private function checkData(): void
    {
        $this->line('Existing data');

        $checks = [
            'In-progress services with no start time' => TransactionDetail::inProgress()->whereNull('started_at'),
            'In-progress services that already have an end time' => TransactionDetail::inProgress()->whereNotNull('ended_at'),
            'In-progress or completed services with no employee' => TransactionDetail::query()
                ->whereIn('service_status', ['in_progress', 'completed'])
                ->whereNull('assigned_employee_id'),
            'Completed services missing a start or end time' => TransactionDetail::query()
                ->where('service_status', 'completed')
                ->where(fn ($query) => $query->whereNull('started_at')->orWhereNull('ended_at')),
            'Services that ended before they started' => TransactionDetail::query()->whereColumn('ended_at', '<', 'started_at'),
            'Pending services that already have a start time' => TransactionDetail::pending()->whereNotNull('started_at'),
            'Paid transactions that still have pending or in-progress services' => ServiceTransaction::query()
                ->where('payment_status', 'paid')
                ->whereHas('details', fn ($query) => $query->whereIn('service_status', ['pending', 'in_progress'])),        
        ];

        foreach ($checks as $label => $query) {
            $count = $query->count();

            $count === 0 ? $this->ok("{$label}: none") : $this->fail("{$label}: {$count}");
        }

        $byStatus = TransactionDetail::query()
            ->selectRaw('service_status, count(*) as total')
            ->groupBy('service_status')
            ->pluck('total', 'service_status');

        $this->line('  Services by status: '.collect(ServiceStatus::cases())
            ->map(fn ($case) => $case->label().' '.($byStatus[$case->value] ?? 0))
            ->implode(' · '));

        $noDuration = TransactionDetail::inProgress()->whereNull('duration')->count();

        $this->line("  In-progress services with no fixed duration (elapsed time only, no countdown): {$noDuration}");
    }
}