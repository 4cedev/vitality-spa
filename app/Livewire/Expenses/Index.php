<?php

namespace App\Livewire\Expenses;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    #[Url(as: 'search', except: '')]
    public string $search = '';

    #[Url(as: 'category', except: '')]
    public string $categoryFilter = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    // Open to any signed-in staff member. What each person can see is decided in the query.
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    // A new search or filter always starts again from page 1.
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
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
            'today' => [$now, $now],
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

    public function resetFilters(): void
    {
        $this->reset(['search', 'categoryFilter', 'statusFilter', 'dateFrom', 'dateTo']);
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

    // The list and the total both use this one query, so they can never disagree.
    private function filteredQuery(): Builder
    {
        // Collapse repeated spaces, then escape LIKE wildcards so "%" and "_"
        // are searched for literally. "!" is the escape character.
        $term = trim((string) preg_replace('/\s+/', ' ', $this->search));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $from = $this->parseDate($this->dateFrom);
        $to = $this->parseDate($this->dateTo);

        return Expense::query()
            ->visibleTo(auth()->user())
            ->when($term !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->whereRaw("expense_id LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("description LIKE ? ESCAPE '!'", [$like])
            ))
            // Only known values are used; anything else in the URL is ignored.
            ->when(
                ExpenseCategory::tryFrom($this->categoryFilter),
                fn ($query, $category) => $query->where('category', $category->value)
            )
            ->when(
                PaymentStatus::tryFrom($this->statusFilter),
                fn ($query, $status) => $query->where('payment_status', $status->value)
            )
            ->when($from, fn ($query) => $query->where('expense_date', '>=', $from->format('Y-m-d')))
            ->when($to, fn ($query) => $query->where('expense_date', '<=', $to->format('Y-m-d')));
    }

    #[Computed]
    public function filtersActive(): bool
    {
        return trim($this->search) !== ''
            || ExpenseCategory::tryFrom($this->categoryFilter) !== null
            || PaymentStatus::tryFrom($this->statusFilter) !== null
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
    public function totalExpenses(): int
    {
        return Expense::query()->visibleTo(auth()->user())->count();
    }

    /**
     * The total of everything that matches, added up in whole centavos by the
     * database, so there are no rounding errors.
     *
     * @return array{count: int, cents: int, unpaid: int}
     */
    #[Computed]
    public function summary(): array
    {
        $row = $this->filteredQuery()
            ->toBase()
            ->selectRaw(
                'COUNT(*) as matched, '
                .'COALESCE(SUM(ROUND(amount * 100)), 0) as cents, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(amount * 100) ELSE 0 END), 0) as unpaid_cents',
                [PaymentStatus::Unpaid->value]
            )
            ->first();

        return [
            'count' => (int) $row->matched,
            'cents' => (int) round((float) $row->cents),
            'unpaid' => (int) round((float) $row->unpaid_cents),
        ];
    }

    #[Computed]
    public function expenses()
    {
        return $this->filteredQuery()
            ->with('recorder') // load every recorder in one query, not one per row
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(15);
    }

    public function render()
    {
        return view('livewire.expenses.index');
    }
}