<?php

namespace App\Livewire\Dashboard;

use App\Support\DashboardStats;
use Illuminate\Support\Str;
use Livewire\Component;

class Index extends Component
{
    // The cards of the business overview. Money totals are for the Administrator only.
    public const OVERVIEW = [
        'income' => ['label' => 'Service income today', 'admin_only' => true],
        'transactions' => ['label' => 'Transactions today', 'admin_only' => false],
        'in_progress' => ['label' => 'Services in progress', 'admin_only' => false],
        'expenses' => ['label' => 'Paid expenses today', 'admin_only' => true],
    ];

    // The three groups of the service activity section (filled in a later step).
    public const ACTIVITY = [
        'pending' => ['label' => 'Pending', 'hint' => 'Waiting to start'],
        'in_progress' => ['label' => 'In progress', 'hint' => 'Being performed now'],
        'completed' => ['label' => 'Completed today', 'hint' => 'Finished since midnight'],
    ];

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    private static function peso(int $cents): string
    {
        return '₱'.number_format($cents / 100, 2);
    }

    /**
     * The value and the short explanation shown on one card.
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

    public function render()
    {
        $isAdmin = auth()->user()->isAdmin();

        // Today is worked out afresh on every render, so the cards roll over at midnight.
        $figures = (new DashboardStats)->overview($isAdmin);

        $cards = collect(self::OVERVIEW)
            // Front Desk is never given the cards that carry money totals.
            ->reject(fn ($card) => $card['admin_only'] && ! $isAdmin)
            ->map(fn ($card, $key) => $card + $this->present($key, $figures));

        return view('livewire.dashboard.index', [
            'isAdmin' => $isAdmin,
            'cards' => $cards,
        ]);
    }
}