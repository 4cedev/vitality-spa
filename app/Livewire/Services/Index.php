<?php

namespace App\Livewire\Services;

use App\Models\Service;
use App\Models\ServiceCategory;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    // Services are readable by any signed-in staff member.
    // Editing and adding are admin-only and handled on their own pages.
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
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
    public function services()
    {
        return Service::query()
            ->with('category') // load all categories in one query, not one per row
            ->orderBy('id')
            ->paginate(10);
    }

    public function render()
    {
        return view('livewire.services.index');
    }
}