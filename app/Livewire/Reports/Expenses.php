<?php

namespace App\Livewire\Reports;

use App\Support\ExpenseReport;
use App\Support\ReportRange;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class Expenses extends Component
{
    // The paging stays inside the component. It is not written into the page address.
    use WithPagination, WithoutUrlPagination;

    public const STATUSES = ['all', 'paid', 'unpaid'];

    // Locked, so the period can only come from the Reports page, never from the browser.
    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    // "expense" counts by the day the money was spent, "payment" by the day it was paid.
    public string $basis = 'expense';

    public string $status = 'all';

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

    public function setBasis(string $basis): void
    {
        if (in_array($basis, ExpenseReport::BASES, true)) {
            $this->basis = $basis;
            // Everything in the payment-date view is paid, so the filter does not apply.
            $this->status = 'all';
            $this->resetPage();
        }
    }

    public function setStatus(string $status): void
    {
        if (in_array($status, self::STATUSES, true)) {
            $this->status = $status;
            $this->resetPage();
        }
    }

    #[Computed]
    public function range(): ReportRange
    {
        return ReportRange::resolve('custom', $this->from, $this->to);
    }

    #[Computed]
    public function report(): ?ExpenseReport
    {
        return $this->range->isValid() ? new ExpenseReport($this->range, $this->basis) : null;
    }

    public function render()
    {
        $report = $this->report;
        $summary = $report?->summary();
        $hasData = $summary !== null && $summary['count'] > 0;
        $byPayment = $this->basis === 'payment';

        return view('livewire.reports.expenses', [
            'summary' => $summary,
            'categories' => $hasData ? $report->byCategory() : collect(),
            'records' => $hasData ? $report->records($byPayment ? 'all' : $this->status) : null,
            // In the payment-date view, what is still owed for this period is shown for information.
            'owed' => $report && $byPayment ? $report->unpaidSpentInPeriod() : null,
        ]);
    }
}