<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Models\Expense;
use App\Models\SalaryRecord;

/**
 * A cash-oriented summary of a period: money actually received from services, less the
 * expenses and salaries actually paid within it. It is not a profit-and-loss statement.
 * Every figure reuses the same code as the matching report, so they cannot disagree.
 */
final class FinancialSummary
{
    public function __construct(private readonly ReportRange $range)
    {
        if (! $range->isValid()) {
            throw new \InvalidArgumentException('The report period is not valid.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function figures(): array
    {
        // Income: paid transactions, by the day they were paid.
        $income = (new IncomeReport($this->range))->summary();

        // Paid expenses: by the day the money was handed over.
        $expenses = (new ExpenseReport($this->range, 'payment'))->summary();

        // Paid salaries: by the day they were paid.
        $salaries = (new SalaryReport($this->range, 'payment'))->summary();

        $balance = $income['net'] - $expenses['paid'] - $salaries['paid'];

        return [
            'income' => $income['net'],
            'income_count' => $income['transactions'],
            'expenses' => $expenses['paid'],
            'expenses_count' => $expenses['paid_count'],
            'salaries' => $salaries['paid'],
            'salaries_count' => $salaries['paid_count'],
            'salary_basic' => $salaries['basic'],
            'salary_commission' => $salaries['commission'],
            'salary_allowance' => $salaries['allowance'],
            'salary_deductions' => $salaries['deductions'],
            'balance' => $balance,
            // The income report's own services must add up to its transactions.
            'reconciles' => $income['reconciles'] && $salaries['reconciles'],
        ];
    }

    /**
     * Money that is owed or waiting, shown for information. None of it is cash that moved
     * in this period, so none of it is in the balance.
     *
     * @return array<string, array{count: int, cents: int}>
     */
    public function notCounted(): array
    {
        $unpaidExpenses = (new ExpenseReport($this->range, 'payment'))->unpaidSpentInPeriod();

        $unpaidSalaries = SalaryRecord::query()
            ->overlapping($this->range->from, $this->range->to)
            ->unpaid()
            ->toBase()
            ->selectRaw('COUNT(*) as matched, COALESCE(SUM(ROUND(net_salary * 100)), 0) as cents')
            ->first();

        $awaiting = (new IncomeReport($this->range))->awaitingPayment();

        return [
            'unpaid_expenses' => $unpaidExpenses,
            'unpaid_salaries' => ['count' => (int) $unpaidSalaries->matched, 'cents' => (int) round((float) $unpaidSalaries->cents)],
            'awaiting_payment' => ['count' => $awaiting['transactions'], 'cents' => $awaiting['net']],
        ];
    }

    // Completed services by category, for the paid transactions of the period.
    public function incomeByCategory()
    {
        return (new IncomeReport($this->range))->byCategory();
    }

    // Paid expenses by category, by payment date.
    public function expensesByCategory()
    {
        return (new ExpenseReport($this->range, 'payment'))->byCategory();
    }

    // Both ends included, like every other report.
    public function includesToday(): bool
    {
        $today = now()->format('Y-m-d');

        return $this->range->from <= $today && $today <= $this->range->to;
    }
}