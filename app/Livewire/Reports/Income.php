<?php

namespace App\Livewire\Reports;

use App\Support\IncomeReport;
use App\Support\ReportRange;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class Income extends Component
{
    // The paging stays inside the component. It is not written into the page address.
    use WithPagination, WithoutUrlPagination;

    public const DETAILS = ['transactions', 'services'];

    // Locked, so the period can only come from the Reports page, never from the browser.
    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    public string $detail = 'transactions';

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

    public function setDetail(string $detail): void
    {
        if (in_array($detail, self::DETAILS, true)) {
            $this->detail = $detail;
            $this->resetPage();
        }
    }

    #[Computed]
    public function range(): ReportRange
    {
        return ReportRange::resolve('custom', $this->from, $this->to);
    }

    #[Computed]
    public function report(): ?IncomeReport
    {
        return $this->range->isValid() ? new IncomeReport($this->range) : null;
    }

    public function render()
    {
        $report = $this->report;
        $summary = $report?->summary();
        $hasIncome = $summary !== null && $summary['transactions'] > 0;

        return view('livewire.reports.income', [
            'summary' => $summary,
            'categories' => $hasIncome ? $report->byCategory() : collect(),
            'services' => $hasIncome ? $report->byService() : collect(),
            'employees' => $hasIncome ? $report->byEmployee() : collect(),
            'awaiting' => $report?->awaitingPayment(),
            'details' => $hasIncome
                ? ($this->detail === 'services' ? $report->serviceLines() : $report->transactions())
                : null,
        ]);
    }
}