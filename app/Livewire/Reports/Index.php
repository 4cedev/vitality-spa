<?php

namespace App\Livewire\Reports;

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
            'basis' => 'Counted by the expense date, the day the money was spent, with the payment status shown for each.',
            'built_in' => 5,
        ],
        'salary' => [
            'label' => 'Salary',
            'title' => 'Salary Report',
            'description' => 'Employee salary records and what has been paid.',
            'basis' => 'Shows the salary records whose pay period overlaps the selected dates, with paid and unpaid amounts.',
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

    // Reports are Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    // Anything unknown in the page address falls back to the first report.
    #[Computed]
    public function currentReport(): string
    {
        return array_key_exists($this->report, self::REPORTS) ? $this->report : 'income';
    }

    public function render()
    {
        return view('livewire.reports.index');
    }
}