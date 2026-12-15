<?php

namespace App\Livewire\Dashboard;

use Livewire\Component;

class Index extends Component
{
    // The cards of the business overview. Money totals are for the Administrator only.
    public const OVERVIEW = [
        'transactions' => ['label' => 'Transactions today', 'admin_only' => false],
        'appointments' => ['label' => 'Appointments today', 'admin_only' => false],
        'ready' => ['label' => 'Ready for payment', 'admin_only' => false],
        'income' => ['label' => 'Income today', 'admin_only' => true],
    ];

    // The three groups of the service activity section.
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

    public function render()
    {
        $isAdmin = auth()->user()->isAdmin();

        return view('livewire.dashboard.index', [
            'isAdmin' => $isAdmin,
            // Front Desk is never given the cards that carry money totals.
            'cards' => collect(self::OVERVIEW)->reject(fn ($card) => $card['admin_only'] && ! $isAdmin),
        ]);
    }
}