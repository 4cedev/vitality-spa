<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The figures shown on the Dashboard. "Today" runs from the first to the last moment of the
 * day in the app timezone, worked out fresh each time. Money figures reuse the same report
 * classes as the Reports page, so the two always agree. The service figures use the same
 * rules as the Session Timer.
 */
final class DashboardStats
{
    // How many ongoing services the dashboard lists. The Session Timer shows all of them.
    public const ONGOING_LIMIT = 8;
    // How many recent transactions the dashboard lists. The Transactions page shows them all.
    public const RECENT_LIMIT = 10;

    private ?Collection $running = null;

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

    // The services being performed right now, loaded once with only the columns needed.
    private function running(): Collection
    {
        return $this->running ??= TransactionDetail::query()
            ->inProgress()
            ->get(['id', 'service_status', 'started_at', 'duration']);
    }

    /**
     * Services being performed right now, and how many have run past their expected time.
     *
     * @return array{count: int, overdue: int}
     */
    public function inProgress(): array
    {
        $now = $this->now ?? now();
        $rows = $this->running();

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

    // Soonest to finish first, like the Session Timer. Sessions with no countdown go last.
    private function ongoingKey(TransactionDetail $detail): array
    {
        return [
            $detail->expectedEndAt()?->getTimestamp() ?? PHP_INT_MAX,
            $detail->started_at?->getTimestamp() ?? 0,
            $detail->id,
        ];
    }

    /**
     * The service activity: how many are pending, in progress and completed today, plus the
     * ongoing services themselves. Cancelled services are in none of them.
     *
     * @return array<string, mixed>
     */
    public function activity(): array
    {
        $now = $this->now ?? now();
        $range = $this->today();

        // The same list as the Session Timer: pending services in unpaid transactions.
        $pending = DB::table('transaction_details')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('transaction_details.service_status', ServiceStatus::Pending->value)
            ->where('service_transactions.payment_status', PaymentStatus::Unpaid->value)
            ->selectRaw('COUNT(*) as matched, COALESCE(SUM(CASE WHEN transaction_details.assigned_employee_id IS NULL THEN 1 ELSE 0 END), 0) as unassigned')
            ->first();

        // Counted by the moment the service ended, whether or not its transaction is paid.
        $completed = TransactionDetail::query()
            ->where('service_status', ServiceStatus::Completed->value)
            ->whereBetween('ended_at', [$range->startString(), $range->endString()])
            ->count();

        $running = $this->running();
        $ordered = $running->sort(fn ($a, $b) => $this->ongoingKey($a) <=> $this->ongoingKey($b))->values();
        $ids = $ordered->take(self::ONGOING_LIMIT)->pluck('id')->all();

        // Only the services that are listed are loaded in full, in one query each for their relations.
        $loaded = $ids === []
            ? collect()
            : TransactionDetail::query()->with('transaction', 'service', 'employee')->whereIn('id', $ids)->get()->keyBy('id');

        return [
            'pending' => (int) $pending->matched,
            'pending_unassigned' => (int) $pending->unassigned,
            'in_progress' => $running->count(),
            'overdue' => $running->filter(fn ($detail) => $detail->isOverdue($now))->count(),
            'completed_today' => $completed,
            'ongoing' => collect($ids)->map(fn ($id) => $loaded->get($id))->filter()->values(),
            'ongoing_more' => max(0, $running->count() - self::ONGOING_LIMIT),
        ];
    }

    /**
     * The latest transactions, newest first by the date they were recorded, then by ID (the
     * same order as the Transactions list). Only the columns the table needs are loaded, and
     * each transaction's services are counted in the same query for the "what is holding it
     * up" note.
     */
    public function recentTransactions(): Collection
    {
        return ServiceTransaction::query()
            ->select(['id', 'transaction_id', 'primary_customer_name', 'transacted_at', 'number_of_customers', 'net_amount', 'payment_status'])
            ->withCount([
                'details',
                'details as completed_count' => fn ($query) => $query->where('service_status', ServiceStatus::Completed->value),
                'details as open_count' => fn ($query) => $query->whereIn('service_status', [ServiceStatus::Pending->value, ServiceStatus::InProgress->value]),
            ])
            ->orderByDesc('transacted_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get();
    }

    /**
     * The period of the financial overview: just today, or the whole month so far.
     */
    public function financialPeriod(string $period): ReportRange
    {
        return ReportRange::resolve($period === 'month' ? 'this_month' : 'today', today: $this->now);
    }
}