<?php

namespace App\Livewire\Salaries;

use App\Models\SalaryRecord;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    // Salary is Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    #[Computed]
    public function totalRecords(): int
    {
        return SalaryRecord::query()->count();
    }

    #[Computed]
    public function records()
    {
        return SalaryRecord::query()
            ->with('employee') // load every employee in one query, not one per row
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