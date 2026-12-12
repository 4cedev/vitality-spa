<?php

namespace App\Livewire\Reports;

use App\Support\ReportRange;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    // The four reports, in the order of the tabs. "basis" says which date each one uses.
    public const REPORTS = [
        'income' => [
            'label' => 'Service & Income',
            'title' => 'Service and Income Report',
            'description' => 'Completed services and the income they brought in.',
            'basis' => 'Counted by the date each transaction was paid. Cancelled services and unpaid transactions are not income.',
            'built_in' => 4,
        ],
        'expenses' => [
            'label' => 'Expenses',
            'title' => 'Expense Report',
            'description' => 'Business expenses, paid and unpaid, by category.',
            'basis' => 'Counted by the expense date, the day the money was spent, or by the payment date. Choose below.',
            'built_in' => 5,
        ],
        'salary' => [
            'label' => 'Salary',
            'title' => 'Salary Report',
            'description' => 'Employee salary records and what has been paid.',
            'basis' => 'Shows salary records whose pay period overlaps the selected dates, or paid records by payment date. Choose below.',
            'built_in' => 6,
        ],
        'summary' => [
            'label' => 'Financial Summary',
            'title' => 'Financial Summary Report',
            'description' => 'Service income compared with paid expenses and paid salaries.',
            'basis' => 'Counts money actually moved: income by the date transactions were paid, expenses and salaries by their payment dates.',
            'built_in' => 7,
        ],
    ];

    #[Url(as: 'report', except: 'income')]
    public string $report = 'income';

    #[Url(as: 'preset', except: 'this_month')]
    public string $preset = ReportRange::DEFAULT_PRESET;

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    // Reports are Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function setPreset(string $preset): void
    {
        if (! array_key_exists($preset, ReportRange::PRESETS)) {
            return;
        }

        if ($preset === 'custom') {
            // Start the custom range from the period that is on screen now.
            if ($this->preset !== 'custom') {
                $current = ReportRange::resolve($this->preset, $this->dateFrom, $this->dateTo);

                if ($current->isValid()) {
                    $this->dateFrom = $current->from;
                    $this->dateTo = $current->to;
                }
            }
        } else {
            // A preset works out its own dates.
            $this->dateFrom = '';
            $this->dateTo = '';
        }

        $this->preset = $preset;
    }

    // Anything unknown in the page address falls back to the first report.
    #[Computed]
    public function currentReport(): string
    {
        return array_key_exists($this->report, self::REPORTS) ? $this->report : 'income';
    }

    // The one period shared by every report.
    #[Computed]
    public function range(): ReportRange
    {
        return ReportRange::resolve($this->preset, $this->dateFrom, $this->dateTo);
    }

    public function render()
    {
        return view('livewire.reports.index');
    }
}