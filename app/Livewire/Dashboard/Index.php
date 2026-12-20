<?php

namespace App\Livewire\Dashboard;

use App\Support\DashboardStats;
use Illuminate\Support\Str;
use Livewire\Component;
use App\Support\FinancialSummary;
use Livewire\Attributes\Url;

class Index extends Component
{
    // The cards of the business overview. Money totals are for the Administrator only.
    public const OVERVIEW = [
        'income' => ['label' => 'Service income today', 'admin_only' => true],
        'transactions' => ['label' => 'Transactions today', 'admin_only' => false],
        'in_progress' => ['label' => 'Services in progress', 'admin_only' => false],
        'expenses' => ['label' => 'Paid expenses today', 'admin_only' => true],
    ];

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    // The financial overview covers one day (default) or the month so far.
    #[Url(as: 'finance', except: 'today')]
    public string $financePeriod = 'today';

    public function setFinancePeriod(string $period): void
    {
        if (in_array($period, ['today', 'month'], true)) {
            $this->financePeriod = $period;
        }
    }

    private static function peso(int $cents): string
    {
        return '₱'.number_format($cents / 100, 2);
    }

    /**
     * The value and the short explanation shown on one overview card.
     *
     * @param  array<string, int>  $figures
     * @return array{value: string, hint: string, alert: bool}
     */
    private function present(string $key, array $figures): array
    {
        return match ($key) {
            'income' => [
                'value' => self::peso($figures['income']),
                'hint' => $figures['income_count'] === 0
                    ? 'No paid transactions yet today'
                    : 'From '.$figures['income_count'].' paid '.Str::plural('transaction', $figures['income_count']).' today',
                'alert' => false,
            ],
            'transactions' => [
                'value' => (string) $figures['transactions'],
                'hint' => $figures['transactions'] === 0 ? 'None recorded yet today' : 'Recorded since midnight',
                'alert' => false,
            ],
            'in_progress' => [
                'value' => (string) $figures['in_progress'],
                'hint' => $figures['in_progress_overdue'] > 0
                    ? $figures['in_progress_overdue'].' past expected time'
                    : ($figures['in_progress'] === 0 ? 'None right now' : 'Being performed now'),
                'alert' => $figures['in_progress_overdue'] > 0,
            ],
            default => [
                'value' => self::peso($figures['expenses']),
                'hint' => $figures['expenses_count'] === 0
                    ? 'No expenses paid yet today'
                    : $figures['expenses_count'].' '.Str::plural('expense', $figures['expenses_count']).' paid today',
                'alert' => false,
            ],
        };
    }

    /**
     * The three counts of the service activity section.
     *
     * @param  array<string, mixed>  $activity
     * @return array<string, array{label: string, value: string, hint: string, alert: bool}>
     */
    private function activityCards(array $activity): array
    {
        $needEmployee = $activity['pending_unassigned'];

        return [
            'pending' => [
                'label' => 'Pending',
                'value' => (string) $activity['pending'],
                'hint' => $needEmployee > 0
                    ? $needEmployee.' '.($needEmployee === 1 ? 'needs' : 'need').' an employee'
                    : ($activity['pending'] === 0 ? 'Nothing waiting to start' : 'Waiting to start'),
                'alert' => $needEmployee > 0,
            ],
            'in_progress' => [
                'label' => 'In progress',
                'value' => (string) $activity['in_progress'],
                'hint' => $activity['overdue'] > 0
                    ? $activity['overdue'].' past expected time'
                    : ($activity['in_progress'] === 0 ? 'None right now' : 'Being performed now'),
                'alert' => $activity['overdue'] > 0,
            ],
            'completed' => [
                'label' => 'Completed today',
                'value' => (string) $activity['completed_today'],
                'hint' => $activity['completed_today'] === 0 ? 'None finished yet today' : 'Finished since midnight',
                'alert' => false,
            ],
        ];
    }

    public function render()
    {
        $isAdmin = auth()->user()->isAdmin();

        // Today is worked out afresh on every render, so everything rolls over at midnight.
        $stats = new DashboardStats;
        $figures = $stats->overview($isAdmin);
        $activity = $stats->activity();

        $cards = collect(self::OVERVIEW)
            // Front Desk is never given the cards that carry money totals.
            ->reject(fn ($card) => $card['admin_only'] && ! $isAdmin)
            ->map(fn ($card, $key) => $card + $this->present($key, $figures));

        return view('livewire.dashboard.index', [
            'isAdmin' => $isAdmin,
            'cards' => $cards,
            'activityCards' => $this->activityCards($activity),
            'ongoing' => $activity['ongoing'],
            'recent' => $stats->recentTransactions(),
            'finance' => $isAdmin ? $this->financialOverview($stats) : null,
            'ongoingMore' => $activity['ongoing_more'],
            'ongoingTotal' => $activity['in_progress'],
            'now' => now(),
        ]);
    }

    /**
     * The cash overview for the chosen period. Only the Administrator gets it, so for
     * Front Desk none of these queries run.
     *
     * @return array<string, mixed>|null
     */
    private function financialOverview(DashboardStats $stats): ?array
    {
        $period = $this->financePeriod === 'month' ? 'month' : 'today';
        $range = $stats->financialPeriod($period);

        $summary = new FinancialSummary($range);

        return [
            'period' => $period,
            'label' => $period === 'month' ? $range->preset === 'this_month' ? now()->format('F Y') : $range->label() : now()->format('l, F j, Y'),
            'range' => $range,
            'figures' => $summary->figures(),
            'notCounted' => $summary->notCounted(),
        ];
    }
}