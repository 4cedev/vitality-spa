<?php

namespace App\Livewire\Services;

use App\Models\Service;
use App\Models\ServiceCategory;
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

    // Services are readable by any signed-in staff member.
    // Editing and adding are admin-only and handled on their own pages.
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

    public function resetFilters(): void
    {
        $this->reset(['search', 'categoryFilter']);
        $this->resetPage();
    }

    #[Computed]
    public function filtersActive(): bool
    {
        return trim($this->search) !== '' || $this->categoryFilter !== '';
    }

    #[Computed]
    public function totalServices(): int
    {
        return Service::count();
    }

    #[Computed]
    public function hasCategories(): bool
    {
        return ServiceCategory::exists();
    }

    #[Computed]
    public function categories()
    {
        return ServiceCategory::query()->orderBy('category_name')->get();
    }

    #[Computed]
    public function services()
    {
        // Collapse repeated spaces, then escape LIKE wildcards so "%" and "_"
        // are searched for literally. "!" is the escape character.
        $term = trim(preg_replace('/\s+/', ' ', $this->search));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        return Service::query()
            ->with('category') // load all categories in one query, not one per row
            ->when($term !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->whereRaw("service_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("service_id LIKE ? ESCAPE '!'", [$like])
            ))
            // Only a numeric category value is used; anything else in the URL is ignored.
            ->when(
                ctype_digit($this->categoryFilter),
                fn ($query) => $query->where('service_category_id', (int) $this->categoryFilter)
            )
            ->orderBy('id')
            ->paginate(10);
    }

    public function render()
    {
        return view('livewire.services.index');
    }
}