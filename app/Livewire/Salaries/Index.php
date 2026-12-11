<?php

namespace App\Livewire\Salaries;

use App\Models\SalaryRecord;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public const TABS = ['unpaid', 'paid', 'all'];

    #[Url(as: 'tab', except: 'unpaid')]
    public string $tab = 'unpaid';

    // Salary is Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    // A new tab always starts again from page 1.
    public function updatedTab(): void
    {
        $this->resetPage();
    }

    // Anything unknown in the page address falls back to the unpaid tab.
    #[Computed]
    public function currentTab(): string
    {
        return in_array($this->tab, self::TABS, true) ? $this->tab : 'unpaid';
    }

    /**
     * How many records, and how much net salary, in each group. The database adds
     * the amounts up in whole centavos, so there are no rounding errors.
     *
     * @return array<string, array{count: int, cents: int}>
     */
    #[Computed]
    public function stats(): array
    {
        $rows = SalaryRecord::query()
            ->toBase()
            ->selectRaw('payment_status, COUNT(*) as matched, COALESCE(SUM(ROUND(net_salary * 100)), 0) as cents')
            ->groupBy('payment_status')
            ->get()
            ->keyBy('payment_status');

        $group = fn (string $status) => [
            'count' => (int) ($rows->get($status)->matched ?? 0),
            'cents' => (int) round((float) ($rows->get($status)->cents ?? 0)),
        ];

        $unpaid = $group('unpaid');
        $paid = $group('paid');

        return [
            'unpaid' => $unpaid,
            'paid' => $paid,
            'all' => ['count' => $unpaid['count'] + $paid['count'], 'cents' => $unpaid['cents'] + $paid['cents']],
        ];
    }

    #[Computed]
    public function totalRecords(): int
    {
        return $this->stats['all']['count'];
    }

    #[Computed]
    public function records()
    {
        return SalaryRecord::query()
            ->with('employee') // load every employee in one query, not one per row
            ->when($this->currentTab !== 'all', fn ($query) => $query->where('payment_status', $this->currentTab))
            ->orderByDesc('pay_period_end')
            ->orderByDesc('pay_period_start')
            ->orderByDesc('id')
            ->paginate(15);
    }

    public function render()
    {
        return view('livewire.salaries.index');
    }
}