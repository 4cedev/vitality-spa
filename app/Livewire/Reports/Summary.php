<?php

namespace App\Livewire\Reports;

use App\Support\FinancialSummary;
use App\Support\ReportRange;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Summary extends Component
{
    // Locked, so the period can only come from the Reports page, never from the browser.
    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    // Reports are Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(string $from = '', string $to = ''): void
    {
        $this->from = $from;
        $this->to = $to;
    }

    #[Computed]
    public function range(): ReportRange
    {
        return ReportRange::resolve('custom', $this->from, $this->to);
    }

    #[Computed]
    public function summary(): ?FinancialSummary
    {
        return $this->range->isValid() ? new FinancialSummary($this->range) : null;
    }

    public function render()
    {
        $summary = $this->summary;

        return view('livewire.reports.summary', [
            'figures' => $summary?->figures(),
            'notCounted' => $summary?->notCounted(),
            'incomeByCategory' => $summary?->incomeByCategory() ?? collect(),
            'expensesByCategory' => $summary?->expensesByCategory() ?? collect(),
            'includesToday' => $summary?->includesToday() ?? false,
        ]);
    }
}