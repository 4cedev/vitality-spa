<?php

namespace App\Console\Commands;

use App\Support\DashboardStats;
use App\Support\FinancialSummary;
use App\Support\Money;
use App\Support\ReportRange;
use Illuminate\Console\Command;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VerifyDashboard extends Command
{
    protected $signature = 'dashboard:verify {--date= : The day to check (YYYY-MM-DD), default today}';

    protected $description = 'Check that the dashboard agrees with the underlying records (read-only)';

    private const COUNT_KEYS = [
        'transactions', 'in_progress', 'in_progress_overdue', 'income_count', 'expenses_count', 'salaries_count',
        'pending', 'pending_unassigned', 'overdue', 'completed_today', 'count',
    ];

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

    private function show(string $key, int $value): string
    {
        if (in_array($key, self::COUNT_KEYS, true)) {
            return (string) $value;
        }

        return ($value < 0 ? '-' : '').'₱'.number_format(abs($value) / 100, 2);
    }

    /**
     * @param  array<string, int>  $expected  what the underlying records add up to
     * @param  array<string, mixed>  $actual  what the dashboard shows
     */
    private function compare(string $label, array $expected, array $actual): void
    {
        $differences = 0;

        foreach ($expected as $key => $value) {
            if (($actual[$key] ?? null) !== $value) {
                $differences++;
                $this->problem("{$label}: {$key} shows ".$this->show($key, (int) ($actual[$key] ?? 0)).' but the records add up to '.$this->show($key, $value));
            }
        }

        if ($differences === 0) {
            $this->ok("{$label} matches the underlying records");
        }
    }

    public function handle(): int
    {
        $date = trim((string) $this->option('date'));

        if ($date !== '') {
            $day = ReportRange::resolve('custom', $date, $date);

            if (! $day->isValid()) {
                $this->line($day->error, 'error');

                return self::FAILURE;
            }

            $now = $date === now()->format('Y-m-d') ? now() : Carbon::parse($date.' 23:59:59');
        } else {
            $now = now();
            $day = ReportRange::resolve('today', today: $now);
        }

        $this->line('Timezone: '.config('app.timezone'));
        $this->line('Day checked: '.$day->label());
        $this->newLine();

        $started = hrtime(true);
        $stats = new DashboardStats($now);

        $this->checkIndexes();
        $this->checkData();
        $this->checkOverview($stats, $day, $now);
        $this->checkActivity($stats, $day, $now);
        $this->checkRecent($stats);
        $this->checkFinancial($stats);

        $this->line('Checked in '.round((hrtime(true) - $started) / 1_000_000).' ms');
        $this->newLine();

        if ($this->problems > 0) {
            $this->line("{$this->problems} problem(s) found.", 'error');

            return self::FAILURE;
        }

        $this->info('The dashboard agrees with the underlying records.');

        return self::SUCCESS;
    }

    private function checkIndexes(): void
    {
        $this->line('Indexes the dashboard relies on');

        $required = [
            'service_transactions' => [['transacted_at'], ['paid_at'], ['payment_status', 'paid_at']],
            'transaction_details' => [['service_status'], ['service_status', 'ended_at']],
            'expenses' => [['payment_date'], ['payment_status']],
            'salary_records' => [['payment_date'], ['payment_status']],
        ];

        foreach ($required as $table => $sets) {
            $indexes = collect(Schema::getIndexes($table));

            foreach ($sets as $columns) {
                $indexes->contains(fn ($index) => $index['columns'] === $columns)
                    ? $this->ok("{$table}: ".implode(', ', $columns))
                    : $this->problem("{$table} has no index on ".implode(', ', $columns));
            }
        }

        $this->newLine();
    }

    // Records that would make a dashboard figure wrong without anything looking broken.
    private function checkData(): void
    {
        $this->line('Records the dashboard depends on');

        $checks = [
            'Completed services with no end time (they would be missed from Completed today)' => DB::table('transaction_details')
                ->where('service_status', 'completed')->whereNull('ended_at'),
            'Services in progress with no start time (their countdown cannot run)' => DB::table('transaction_details')
                ->where('service_status', 'in_progress')->whereNull('started_at'),
            'Services that ended before they started' => DB::table('transaction_details')
                ->whereColumn('ended_at', '<', 'started_at'),
            'Paid transactions that still have pending or in-progress services' => DB::table('service_transactions')
                ->where('payment_status', 'paid')
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('transaction_details')
                    ->whereColumn('transaction_details.service_transaction_id', 'service_transactions.id')
                    ->whereIn('transaction_details.service_status', ['pending', 'in_progress'])),
        ];

        foreach ($checks as $label => $query) {
            $count = $query->count();

            $count === 0 ? $this->ok("{$label}: none") : $this->problem("{$label}: {$count}");
        }

        $this->newLine();
    }

    private function checkOverview(DashboardStats $stats, ReportRange $day, CarbonInterface $now): void
    {
        $this->line('Overview cards');

        $transactions = DB::table('service_transactions')
            ->whereBetween('transacted_at', [$day->startString(), $day->endString()])
            ->count();

        $income = $this->income($day);
        $expenses = $this->expenses($day, 'paid');
        [$running, $overdue] = $this->running($now);

        $this->compare('Cards', [
            'transactions' => $transactions,
            'in_progress' => count($running),
            'in_progress_overdue' => $overdue,
            'income' => $income['cents'],
            'income_count' => $income['count'],
            'expenses' => $expenses['cents'],
            'expenses_count' => $expenses['count'],
        ], $stats->overview(true));

        $this->newLine();
    }

    private function checkActivity(DashboardStats $stats, ReportRange $day, CarbonInterface $now): void
    {
        $this->line('Service activity');

        $pending = 0;
        $unassigned = 0;

        $rows = DB::table('transaction_details')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('transaction_details.service_status', 'pending')
            ->where('service_transactions.payment_status', 'unpaid')
            ->select(['transaction_details.assigned_employee_id'])
            ->cursor();

        foreach ($rows as $row) {
            $pending++;
            $unassigned += $row->assigned_employee_id === null ? 1 : 0;
        }

        $completed = DB::table('transaction_details')
            ->where('service_status', 'completed')
            ->whereBetween('ended_at', [$day->startString(), $day->endString()])
            ->count();

        [$running, $overdue] = $this->running($now);

        $activity = $stats->activity();

        $this->compare('Activity counts', [
            'pending' => $pending,
            'pending_unassigned' => $unassigned,
            'in_progress' => count($running),
            'overdue' => $overdue,
            'completed_today' => $completed,
        ], $activity);

        // The ongoing list: the first services to finish, in the Session Timer's order.
        usort($running, fn ($a, $b) => $a['key'] <=> $b['key']);

        $expected = array_map(fn ($row) => $row['id'], array_slice($running, 0, DashboardStats::ONGOING_LIMIT));
        $actual = $activity['ongoing']->pluck('id')->all();

        $expected === $actual
            ? $this->ok('The ongoing list holds the right services in the right order')
            : $this->problem('The ongoing list shows services ['.implode(', ', $actual).'] but should show ['.implode(', ', $expected).']');

        $this->compare('Ongoing list size', ['count' => count($expected)], ['count' => $activity['ongoing']->count()]);

        $this->newLine();
    }

    private function checkRecent(DashboardStats $stats): void
    {
        $this->line('Recent transactions');

        $expected = DB::table('service_transactions')
            ->orderByDesc('transacted_at')->orderByDesc('id')
            ->limit(DashboardStats::RECENT_LIMIT)
            ->get(['transaction_id', 'payment_status', 'net_amount'])
            ->map(fn ($row) => $row->transaction_id.' | '.$row->payment_status.' | '.Money::cents($row->net_amount))
            ->all();

        $actual = $stats->recentTransactions()
            ->map(fn ($row) => $row->transaction_id.' | '.$row->payment_status->value.' | '.Money::cents($row->net_amount))
            ->all();

        $expected === $actual
            ? $this->ok('The latest '.count($expected).' transactions, their payment statuses and amounts match')
            : $this->problem("The recent transactions do not match the database.\n    Dashboard: ".implode('; ', $actual)."\n    Database:  ".implode('; ', $expected));

        $this->newLine();
    }

    private function checkFinancial(DashboardStats $stats): void
    {
        $this->line('Financial overview');

        foreach (['today' => 'today', 'month' => 'this month'] as $period => $label) {
            $range = $stats->financialPeriod($period);

            $income = $this->income($range);
            $expenses = $this->expenses($range, 'paid');
            $salaries = $this->salaries($range, 'paid');

            $summary = new FinancialSummary($range);

            $this->compare("Cash balance for {$label}", [
                'income' => $income['cents'],
                'income_count' => $income['count'],
                'expenses' => $expenses['cents'],
                'expenses_count' => $expenses['count'],
                'salaries' => $salaries['cents'],
                'salaries_count' => $salaries['count'],
                'balance' => $income['cents'] - $expenses['cents'] - $salaries['cents'],
            ], $summary->figures());

            $unpaidExpenses = $this->expenses($range, 'unpaid');
            $unpaidSalaries = $this->salaries($range, 'unpaid');

            $notCounted = $summary->notCounted();

            $this->compare("Unpaid items for {$label} (information only)", [
                'count' => $unpaidExpenses['count'],
                'cents' => $unpaidExpenses['cents'],
            ], $notCounted['unpaid_expenses']);

            $this->compare("Unpaid salary records for {$label} (information only)", [
                'count' => $unpaidSalaries['count'],
                'cents' => $unpaidSalaries['cents'],
            ], $notCounted['unpaid_salaries']);
        }

        $this->newLine();
    }

    // The figures below come straight from the tables, added up here in PHP rather than in SQL.

    /**
     * @return array{count: int, cents: int}
     */
    private function income(ReportRange $range): array
    {
        $total = ['count' => 0, 'cents' => 0];

        $rows = DB::table('service_transactions')
            ->where('payment_status', 'paid')
            ->whereBetween('paid_at', [$range->startString(), $range->endString()])
            ->select(['net_amount'])
            ->cursor();

        foreach ($rows as $row) {
            $total['count']++;
            $total['cents'] += Money::cents($row->net_amount);
        }

        return $total;
    }

    /**
     * Paid expenses are found by their payment date, unpaid ones by the day they were spent.
     *
     * @return array{count: int, cents: int}
     */
    private function expenses(ReportRange $range, string $status): array
    {
        $total = ['count' => 0, 'cents' => 0];

        $query = DB::table('expenses')->whereNull('deleted_at')->where('payment_status', $status);

        $status === 'paid'
            ? $query->whereBetween('payment_date', [$range->from, $range->to])
            : $query->whereBetween('expense_date', [$range->from, $range->to]);

        foreach ($query->select(['amount'])->cursor() as $row) {
            $total['count']++;
            $total['cents'] += Money::cents($row->amount);
        }

        return $total;
    }

    /**
     * Paid salaries are found by their payment date, unpaid ones by a pay period that overlaps the dates.
     *
     * @return array{count: int, cents: int}
     */
    private function salaries(ReportRange $range, string $status): array
    {
        $total = ['count' => 0, 'cents' => 0];

        $query = DB::table('salary_records')->whereNull('deleted_at')->where('payment_status', $status);

        $status === 'paid'
            ? $query->whereBetween('payment_date', [$range->from, $range->to])
            : $query->where('pay_period_end', '>=', $range->from)->where('pay_period_start', '<=', $range->to);

        foreach ($query->select(['net_salary'])->cursor() as $row) {
            $total['count']++;
            $total['cents'] += Money::cents($row->net_salary);
        }

        return $total;
    }

    /**
     * The services in progress, each with the key the Session Timer orders them by, and how many
     * have run past their expected time.
     *
     * @return array{0: array<int, array{id: int, key: array<int, int>}>, 1: int}
     */
    private function running(CarbonInterface $now): array
    {
        $rows = [];
        $overdue = 0;

        foreach (DB::table('transaction_details')->where('service_status', 'in_progress')->get(['id', 'started_at', 'duration']) as $row) {
            $started = $row->started_at ? Carbon::parse($row->started_at)->getTimestamp() : 0;
            $end = ($row->started_at && $row->duration) ? Carbon::parse($row->started_at)->addMinutes((int) $row->duration)->getTimestamp() : PHP_INT_MAX;

            if ($end !== PHP_INT_MAX && $end < $now->getTimestamp()) {
                $overdue++;
            }

            $rows[] = ['id' => (int) $row->id, 'key' => [$end, $started, (int) $row->id]];
        }

        return [$rows, $overdue];
    }
}