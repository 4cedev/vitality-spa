<?php

namespace App\Livewire\Expenses;

use App\Livewire\Expenses\Concerns\ManagesExpenseForm;
use App\Models\Expense;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Component;

class Create extends Component
{
    use ManagesExpenseForm;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function mount(): void
    {
        $today = now()->format('Y-m-d');

        $this->expense_date = $today;
        $this->payment_date = $today;
    }

    public function save(): void
    {
        $data = $this->validatedExpenseData();

        try {
            // expense_id and recorded_by are set by the model. If two people save at the
            // same instant and collide on the unique index, try again with the next number.
            $expense = retry(
                3,
                fn () => Expense::create($data),
                0,
                fn ($e) => $e instanceof UniqueConstraintViolationException,
            );
        } catch (\DomainException $e) {
            // The model's own safety net refused it. The form checks first, so this is rare.
            $this->formError = $e->getMessage();

            return;
        }

        session()->flash('status', "Expense {$expense->expense_id} ({$expense->category->label()}, ₱"
            .number_format((float) $expense->amount, 2).') was recorded.');

        $this->redirectRoute('expenses.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.expenses.create');
    }
}