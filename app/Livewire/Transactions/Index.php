<?php

namespace App\Livewire\Transactions;

use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Models\ServiceTransaction;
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

    #[Url(as: 'type', except: '')]
    public string $typeFilter = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    // A new search or filter always starts again from page 1.
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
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

    public function filterToday(): void
    {
        $today = now()->format('Y-m-d');

        $this->dateFrom = $today;
        $this->dateTo = $today;
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'typeFilter', 'statusFilter', 'dateFrom', 'dateTo']);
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

    #[Computed]
    public function filtersActive(): bool
    {
        return trim($this->search) !== ''
            || TransactionType::tryFrom($this->typeFilter) !== null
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
    public function totalTransactions(): int
    {
        return ServiceTransaction::count();
    }

    #[Computed]
    public function transactions()
    {
        // Collapse repeated spaces, then escape LIKE wildcards so "%" and "_"
        // are searched for literally. "!" is the escape character.
        $term = trim(preg_replace('/\s+/', ' ', $this->search));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $from = $this->parseDate($this->dateFrom);
        $to = $this->parseDate($this->dateTo);

        return ServiceTransaction::query()
            // Counts for the payment note, without loading every line.
            ->withCount([
                'details',
                'details as completed_count' => fn ($query) => $query->where('service_status', 'completed'),
                'details as open_count' => fn ($query) => $query->whereIn('service_status', ['pending', 'in_progress']),
            ])
            ->when($term !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->whereRaw("transaction_id LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("primary_customer_name LIKE ? ESCAPE '!'", [$like])
            ))
            // Only known values are used; anything else in the URL is ignored.
            ->when(
                TransactionType::tryFrom($this->typeFilter),
                fn ($query, $type) => $query->where('transaction_type', $type->value)
            )
            ->when(
                PaymentStatus::tryFrom($this->statusFilter),
                fn ($query, $status) => $query->where('payment_status', $status->value)
            )
            ->when($from, fn ($query) => $query->where('transacted_at', '>=', $from->copy()->startOfDay()))
            ->when($to, fn ($query) => $query->where('transacted_at', '<=', $to->copy()->endOfDay()))
            ->orderByDesc('transacted_at')
            ->orderByDesc('id')
            ->paginate(15);
    }

    public function render()
    {
        return view('livewire.transactions.index');
    }
}