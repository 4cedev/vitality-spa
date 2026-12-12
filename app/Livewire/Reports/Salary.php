<?php

namespace App\Livewire\Reports;

use App\Support\ReportRange;
use App\Support\SalaryReport;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class Salary extends Component
{
    // The paging stays inside the component. It is not written into the page address.
    use WithPagination, WithoutUrlPagination;

    public const STATUSES = ['all', 'paid', 'unpaid'];

    // Locked, so the period can only come from the Reports page, never from the browser.
    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    // "period" finds records whose pay period overlaps the dates, "payment" finds paid records by payment date.
    public string $basis = 'period';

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
        if (in_array($basis, SalaryReport::BASES, true)) {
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
    public function report(): ?SalaryReport
    {
        return $this->range->isValid() ? new SalaryReport($this->range, $this->basis) : null;
    }

    public function render()
    {
        $report = $this->report;
        $summary = $report?->summary();
        $hasData = $summary !== null && $summary['count'] > 0;

        return view('livewire.reports.salary', [
            'summary' => $summary,
            'records' => $hasData ? $report->records($this->basis === 'payment' ? 'all' : $this->status) : null,
        ]);
    }
}