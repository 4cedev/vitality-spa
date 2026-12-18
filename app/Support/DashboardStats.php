<?php

namespace App\Support;

use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Carbon\CarbonInterface;

/**
 * The figures shown on the Dashboard. "Today" runs from the first to the last moment of the
 * day in the app timezone, worked out fresh each time. Money figures reuse the same report
 * classes as the Reports page, so the two always agree.
 */
final class DashboardStats
{
    public function __construct(private readonly ?CarbonInterface $now = null) {}

    public function today(): ReportRange
    {
        return ReportRange::resolve('today', today: $this->now);
    }

    // Every transaction recorded today, paid or not.
    public function transactionsToday(): int
    {
        $range = $this->today();

        return ServiceTransaction::query()
            ->whereBetween('transacted_at', [$range->startString(), $range->endString()])
            ->count();
    }

    /**
     * Services being performed right now, and how many have run past their expected time.
     * Only the few columns needed are loaded, and the number in progress at one time is small.
     *
     * @return array{count: int, overdue: int}
     */
    public function inProgress(): array
    {
        $now = $this->now ?? now();

        $rows = TransactionDetail::query()->inProgress()->get(['id', 'service_status', 'started_at', 'duration']);

        return [
            'count' => $rows->count(),
            'overdue' => $rows->filter(fn ($detail) => $detail->isOverdue($now))->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function overview(bool $includeMoney): array
    {
        $inProgress = $this->inProgress();

        $figures = [
            'transactions' => $this->transactionsToday(),
            'in_progress' => $inProgress['count'],
            'in_progress_overdue' => $inProgress['overdue'],
        ];

        if (! $includeMoney) {
            return $figures;
        }

        $range = $this->today();
        $income = (new IncomeReport($range))->summary();
        $expenses = (new ExpenseReport($range, 'payment'))->summary();

        return $figures + [
            'income' => $income['net'],
            'income_count' => $income['transactions'],
            'expenses' => $expenses['paid'],
            'expenses_count' => $expenses['paid_count'],
        ];
    }
}