<?php

namespace App\Console\Commands;

use App\Support\ExpenseReport;
use App\Support\FinancialSummary;
use App\Support\IncomeReport;
use App\Support\Money;
use App\Support\ReportRange;
use App\Support\SalaryReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class VerifyReports extends Command
{
    protected $signature = 'reports:verify {--from= : First day to check (YYYY-MM-DD)} {--to= : Last day to check (YYYY-MM-DD)}';

    protected $description = 'Check that the reports agree with the underlying records (read-only)';

    private const COUNT_KEYS = ['count', 'transactions', 'performed', 'paid_count', 'unpaid_count', 'income_count', 'expenses_count', 'salaries_count'];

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
     * @param  array<string, mixed>  $actual  what the report shows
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
        $this->line('Timezone: '.config('app.timezone'));
        $this->newLine();

        $periods = $this->periods();

        if ($periods === null) {
            return self::FAILURE;
        }

        $this->checkIndexes();

        foreach ($periods as $range) {
            $this->line('Period: '.$range->label().' ('.$range->days().' '.Str::plural('day', $range->days()).')');

            $started = hrtime(true);

            $this->checkIncome($range);
            $this->checkExpenses($range);
            $this->checkSalary($range);
            $this->checkSummary($range);
            $this->checkPartition($range);

            $this->line('  Checked in '.round((hrtime(true) - $started) / 1_000_000).' ms');
            $this->newLine();
        }

        if ($this->problems > 0) {
            $this->line("{$this->problems} problem(s) found.", 'error');

            return self::FAILURE;
        }

        $this->info('The reports agree with the underlying records.');

        return self::SUCCESS;
    }

    /**
     * @return array<int, ReportRange>|null
     */
    private function periods(): ?array
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');

        if ($from !== '' || $to !== '') {
            $range = ReportRange::resolve('custom', $from, $to);

            if (! $range->isValid()) {
                $this->line($range->error, 'error');

                return null;
            }

            return [$range];
        }

        // With no dates: this month and last month.
        $lastMonth = now()->subMonthNoOverflow();

        return [
            ReportRange::resolve('this_month'),
            ReportRange::resolve('custom', $lastMonth->startOfMonth()->format('Y-m-d'), $lastMonth->endOfMonth()->format('Y-m-d')),
        ];
    }

    private function checkIndexes(): void
    {
        $this->line('Indexes the reports rely on');

        $required = [
            'service_transactions' => [['paid_at'], ['payment_status', 'paid_at']],
            'transaction_details' => [['service_status']],
            'expenses' => [['expense_date'], ['payment_date'], ['payment_status'], ['category']],
            'salary_records' => [['pay_period_end'], ['payment_date'], ['payment_status']],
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

    private function checkIncome(ReportRange $range): void
    {
        $this->line(' Service and income report');

        $report = new IncomeReport($range);
        $summary = $report->summary();
        $transactions = $this->transactionTotals($range);
        $lines = $this->lineTotals($range);

        $this->compare('Income', $transactions, $summary);
        $this->compare('Services performed and commission', ['performed' => $lines['performed'], 'commission' => $lines['commission']], $summary);

        $adds = $lines['gross'] === $transactions['gross']
            && $lines['discount'] === $transactions['discount']
            && $lines['net'] === $transactions['net'];

        $adds
            ? $this->ok('Income: the completed services add up to the transaction totals')
            : $this->problem('Income: the completed services do not add up to the transaction totals');

        if ($summary['reconciles'] !== $adds) {
            $this->problem("Income: the report's own reconciliation check disagrees with the records");
        }

        $expectedLines = ['performed' => $lines['performed'], 'net' => $lines['net'], 'commission' => $lines['commission']];

        foreach (['category' => $report->byCategory(), 'service' => $report->byService(), 'employee' => $report->byEmployee()] as $name => $rows) {
            $this->compare("Income by {$name}", $expectedLines, [
                'performed' => $rows->sum('performed'),
                'net' => $rows->sum('net'),
                'commission' => $rows->sum('commission'),
            ]);
        }

        // Each transaction and each service line must be listed exactly once.
        $this->compare('Income listings', ['transactions' => $transactions['transactions'], 'performed' => $lines['performed']], [
            'transactions' => $report->transactions(1)->total(),
            'performed' => $report->serviceLines(1)->total(),
        ]);
    }

    private function checkExpenses(ReportRange $range): void
    {
        $this->line(' Expense report');

        foreach (['expense' => 'by expense date', 'payment' => 'by payment date'] as $basis => $label) {
            $report = new ExpenseReport($range, $basis);
            $expected = $this->expenseTotals($range, $basis);

            $this->compare("Expenses {$label}", $expected, $report->summary());

            if ($expected['paid'] + $expected['unpaid'] !== $expected['total']) {
                $this->problem("Expenses {$label}: some expenses are neither paid nor unpaid");
            }

            $rows = $report->byCategory();

            $this->compare("Expense categories {$label}", [
                'count' => $expected['count'],
                'total' => $expected['total'],
                'paid' => $expected['paid'],
                'unpaid' => $expected['unpaid'],
            ], [
                'count' => $rows->sum('count'),
                'total' => $rows->sum('total'),
                'paid' => $rows->sum('paid'),
                'unpaid' => $rows->sum('unpaid'),
            ]);

            $this->compare("Expense list {$label}", ['count' => $expected['count']], ['count' => $report->records('all', 1)->total()]);
        }
    }

    private function checkSalary(ReportRange $range): void
    {
        $this->line(' Salary report');

        foreach (['period' => 'by pay period', 'payment' => 'by payment date'] as $basis => $label) {
            $report = new SalaryReport($range, $basis);
            $expected = $this->salaryTotals($range, $basis);

            $this->compare("Salary {$label}", $expected, $report->summary());

            $expected['basic'] + $expected['commission'] + $expected['allowance'] - $expected['deductions'] === $expected['net']
                ? $this->ok("Salary {$label}: the saved net salaries equal basic + commission + allowance - deductions")
                : $this->problem("Salary {$label}: the saved net salaries do not equal basic + commission + allowance - deductions");

            $this->compare("Salary list {$label}", ['count' => $expected['count']], ['count' => $report->records('all', 1)->total()]);
        }
    }

    private function checkSummary(ReportRange $range): void
    {
        $this->line(' Financial summary');

        $income = $this->transactionTotals($range);
        $paidExpenses = $this->expenseTotals($range, 'payment');
        $paidSalaries = $this->salaryTotals($range, 'payment');

        $this->compare('Financial summary', [
            'income' => $income['net'],
            'income_count' => $income['transactions'],
            'expenses' => $paidExpenses['paid'],
            'expenses_count' => $paidExpenses['paid_count'],
            'salaries' => $paidSalaries['paid'],
            'salaries_count' => $paidSalaries['paid_count'],
            'balance' => $income['net'] - $paidExpenses['paid'] - $paidSalaries['paid'],
        ], (new FinancialSummary($range))->figures());
    }

    // Splitting a period in two must add up to the whole, or something is counted twice (or missed).
    private function checkPartition(ReportRange $range): void
    {
        if ($range->days() < 2) {
            $this->ok('A single-day period cannot be split, so the double-counting check is skipped');

            return;
        }

        $first = CarbonImmutable::parse($range->from);
        $middle = $first->addDays(intdiv($range->days() - 1, 2));
        $left = ReportRange::resolve('custom', $range->from, $middle->format('Y-m-d'));
        $right = ReportRange::resolve('custom', $middle->addDay()->format('Y-m-d'), $range->to);

        if (! $left->isValid() || ! $right->isValid()) {
            $this->problem('The period could not be split to check for double counting');

            return;
        }

        $whole = (new FinancialSummary($range))->figures();
        $a = (new FinancialSummary($left))->figures();
        $b = (new FinancialSummary($right))->figures();

        $differences = 0;

        foreach (['income', 'expenses', 'salaries', 'balance'] as $key) {
            if ($a[$key] + $b[$key] !== $whole[$key]) {
                $differences++;
                $this->problem("Splitting the period in two gives {$key} of ".$this->show($key, $a[$key] + $b[$key]).' but the whole period shows '.$this->show($key, $whole[$key]));
            }
        }

        if ($differences === 0) {
            $this->ok('Splitting the period in two adds up to the whole period, so nothing is counted twice');
        }
    }

    // The figures below come straight from the tables, added up here in PHP rather than in SQL.

    /**
     * @return array<string, int>
     */
    private function transactionTotals(ReportRange $range): array
    {
        $totals = ['transactions' => 0, 'gross' => 0, 'discount' => 0, 'net' => 0];

        $rows = DB::table('service_transactions')
            ->where('payment_status', 'paid')
            ->whereBetween('paid_at', [$range->startString(), $range->endString()])
            ->select(['total_amount', 'discount_amount', 'net_amount'])
            ->cursor();

        foreach ($rows as $row) {
            $totals['transactions']++;
            $totals['gross'] += Money::cents($row->total_amount);
            $totals['discount'] += Money::cents($row->discount_amount);
            $totals['net'] += Money::cents($row->net_amount);
        }

        return $totals;
    }

    /**
     * @return array<string, int>
     */
    private function lineTotals(ReportRange $range): array
    {
        $totals = ['performed' => 0, 'gross' => 0, 'discount' => 0, 'net' => 0, 'commission' => 0];

        $rows = DB::table('transaction_details')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('service_transactions.payment_status', 'paid')
            ->where('transaction_details.service_status', 'completed')
            ->whereBetween('service_transactions.paid_at', [$range->startString(), $range->endString()])
            ->select(['transaction_details.service_price', 'transaction_details.discount_amount', 'transaction_details.net_amount', 'transaction_details.commission'])
            ->cursor();

        foreach ($rows as $row) {
            $totals['performed']++;
            $totals['gross'] += Money::cents($row->service_price);
            $totals['discount'] += Money::cents($row->discount_amount);
            $totals['net'] += Money::cents($row->net_amount);
            $totals['commission'] += Money::cents($row->commission);
        }

        return $totals;
    }

    /**
     * @return array<string, int>
     */
    private function expenseTotals(ReportRange $range, string $basis): array
    {
        $totals = ['count' => 0, 'total' => 0, 'paid_count' => 0, 'paid' => 0, 'unpaid_count' => 0, 'unpaid' => 0];

        $query = DB::table('expenses')->whereNull('deleted_at');

        if ($basis === 'payment') {
            $query->where('payment_status', 'paid')->whereBetween('payment_date', [$range->from, $range->to]);
        } else {
            $query->whereBetween('expense_date', [$range->from, $range->to]);
        }

        foreach ($query->select(['amount', 'payment_status'])->cursor() as $row) {
            $cents = Money::cents($row->amount);

            $totals['count']++;
            $totals['total'] += $cents;

            if ($row->payment_status === 'paid') {
                $totals['paid_count']++;
                $totals['paid'] += $cents;
            } elseif ($row->payment_status === 'unpaid') {
                $totals['unpaid_count']++;
                $totals['unpaid'] += $cents;
            }
        }

        return $totals;
    }

    /**
     * @return array<string, int>
     */
    private function salaryTotals(ReportRange $range, string $basis): array
    {
        $totals = [
            'count' => 0, 'basic' => 0, 'commission' => 0, 'allowance' => 0, 'deductions' => 0, 'net' => 0,
            'paid_count' => 0, 'paid' => 0, 'unpaid_count' => 0, 'unpaid' => 0,
        ];

        $query = DB::table('salary_records')->whereNull('deleted_at');

        if ($basis === 'payment') {
            $query->where('payment_status', 'paid')->whereBetween('payment_date', [$range->from, $range->to]);
        } else {
            $query->where('pay_period_end', '>=', $range->from)->where('pay_period_start', '<=', $range->to);
        }

        $rows = $query->select(['basic_salary', 'total_commission', 'allowance', 'deductions', 'net_salary', 'payment_status'])->cursor();

        foreach ($rows as $row) {
            $net = Money::cents($row->net_salary);

            $totals['count']++;
            $totals['basic'] += Money::cents($row->basic_salary);
            $totals['commission'] += Money::cents($row->total_commission);
            $totals['allowance'] += Money::cents($row->allowance);
            $totals['deductions'] += Money::cents($row->deductions);
            $totals['net'] += $net;

            if ($row->payment_status === 'paid') {
                $totals['paid_count']++;
                $totals['paid'] += $net;
            } elseif ($row->payment_status === 'unpaid') {
                $totals['unpaid_count']++;
                $totals['unpaid'] += $net;
            }
        }

        return $totals;
    }
}