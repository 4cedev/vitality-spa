<?php

namespace App\Livewire\Salaries;

use App\Models\SalaryRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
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

    #[Url(as: 'search', except: '')]
    public string $search = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    // Salary is Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    // A new tab, search or date always starts again from page 1.
    public function updatedTab(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
    }

    public function quickRange(string $range): void
    {
        $now = now();

        $dates = match ($range) {
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'last_month' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            default => null,
        };

        if (! $dates) {
            return;
        }

        $this->dateFrom = $dates[0]->format('Y-m-d');
        $this->dateTo = $dates[1]->format('Y-m-d');
        $this->resetPage();
    }

    // Clears the search and the dates. The tab (paid or unpaid) is left as it is.
    public function resetFilters(): void
    {
        $this->reset(['search', 'dateFrom', 'dateTo']);
        $this->resetPage();
    }

    // Only a real calendar date counts; anything else (including 2026-02-31) is ignored.
    private function parseDate(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    // Search and dates, without the tab. The tab counts, the totals and the list all start here.
    private function baseQuery(): Builder
    {
        // Collapse repeated spaces, then escape LIKE wildcards so "%" and "_"
        // are searched for literally. "!" is the escape character.
        $term = trim((string) preg_replace('/\s+/', ' ', $this->search));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $from = $this->parseDate($this->dateFrom);
        $to = $this->parseDate($this->dateTo);

        return SalaryRecord::query()
            ->when($term !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->whereRaw("salary_records.salary_id LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('employee', fn ($employee) => $employee
                        ->whereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("employee_id LIKE ? ESCAPE '!'", [$like]))
            ))
            // Records whose pay period shares at least one day with the chosen dates.
            ->when($from, fn ($query) => $query->where('pay_period_end', '>=', $from->format('Y-m-d')))
            ->when($to, fn ($query) => $query->where('pay_period_start', '<=', $to->format('Y-m-d')));
    }

    // Anything unknown in the page address falls back to the unpaid tab.
    #[Computed]
    public function currentTab(): string
    {
        return in_array($this->tab, self::TABS, true) ? $this->tab : 'unpaid';
    }

    #[Computed]
    public function filtersActive(): bool
    {
        return trim($this->search) !== ''
            || $this->parseDate($this->dateFrom) !== null
            || $this->parseDate($this->dateTo) !== null;
    }

    #[Computed]
    public function dateRangeInvalid(): bool
    {
        $from = $this->parseDate($this->dateFrom);
        $to = $this->parseDate($this->dateTo);

        return $from !== null && $to !== null && $from->gt($to);
    }

    #[Computed]
    public function totalRecords(): int
    {
        return SalaryRecord::query()->count();
    }

    /**
     * How many records, and how much net salary, in each tab for the current search
     * and dates. The database adds the amounts up in whole centavos.
     *
     * @return array<string, array{count: int, cents: int}>
     */
    #[Computed]
    public function stats(): array
    {
        $rows = $this->baseQuery()
            ->toBase()
            ->selectRaw('salary_records.payment_status, COUNT(*) as matched, COALESCE(SUM(ROUND(salary_records.net_salary * 100)), 0) as cents')
            ->groupBy('salary_records.payment_status')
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
    public function records()
    {
        return $this->baseQuery()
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