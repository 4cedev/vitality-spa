<?php

namespace App\Livewire\Expenses;

use App\Models\Expense;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    // Open to any signed-in staff member. What each person can see is decided in the query.
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    #[Computed]
    public function totalExpenses(): int
    {
        return Expense::query()->visibleTo(auth()->user())->count();
    }

    #[Computed]
    public function expenses()
    {
        return Expense::query()
            ->visibleTo(auth()->user())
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