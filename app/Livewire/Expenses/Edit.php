<?php

namespace App\Livewire\Expenses;

use App\Enums\PaymentStatus;
use App\Livewire\Expenses\Concerns\ManagesExpenseForm;
use App\Models\Expense;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Edit extends Component
{
    use ManagesExpenseForm;

    // Locked, so the browser cannot point this form at a different expense.
    #[Locked]
    public int $expenseId = 0;

    // When the expense was loaded, to notice if someone else changed it meanwhile.
    #[Locked]
    public string $loadedVersion = '';

    // Runs on every request to this component, so Front Desk cannot call any action.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(Expense $expense): void
    {
        $this->expenseId = $expense->id;
        $this->expense_date = $expense->expense_date->format('Y-m-d');
        $this->category = $expense->category->value;
        $this->description = $expense->description;
        $this->amount = (string) $expense->amount;
        $this->payment_status = $expense->payment_status->value;
        $this->payment_date = $expense->payment_date?->format('Y-m-d') ?? '';
        $this->loadedVersion = $expense->updated_at->format('Y-m-d H:i:s');
    }

    #[Computed]
    public function expense(): ?Expense
    {
        return Expense::query()->with('recorder')->find($this->expenseId);
    }

    #[Computed]
    public function wasPaid(): bool
    {
        return $this->expense?->payment_status === PaymentStatus::Paid;
    }

    private function gone(): void
    {
        session()->flash('status', 'That expense no longer exists.');

        $this->redirectRoute('expenses.index', navigate: true);
    }

    public function save(): void
    {
        $current = Expense::find($this->expenseId);

        if (! $current) {
            $this->gone();

            return;
        }

        // A paid expense stays paid, whatever was sent from the browser.
        if ($current->payment_status === PaymentStatus::Paid) {
            $this->payment_status = PaymentStatus::Paid->value;
        }

        $data = $this->validatedExpenseData();

        try {
            $outcome = DB::transaction(function () use ($data) {
                // Lock the row so two edits at the same moment cannot overwrite each other.
                $expense = Expense::query()->lockForUpdate()->find($this->expenseId);

                if (! $expense) {
                    return ['gone'];
                }

                if ($expense->updated_at->format('Y-m-d H:i:s') !== $this->loadedVersion) {
                    return ['stale'];
                }

                $wasPaid = $expense->payment_status === PaymentStatus::Paid;

                // expense_id, recorded_by and created_at are never touched here, and the
                // model refuses to set a paid expense back to unpaid.
                $expense->fill($data);
                $changed = $expense->isDirty();
                $expense->save();

                return ['saved', $expense, $changed, ! $wasPaid && $expense->payment_status === PaymentStatus::Paid];
            });
        } catch (\DomainException $e) {
            // The model's own safety net refused it. The form checks first, so this is rare.
            $this->formError = $e->getMessage();

            return;
        }

        if ($outcome[0] === 'gone') {
            $this->gone();

            return;
        }

        if ($outcome[0] === 'stale') {
            $this->formError = 'This expense was changed by someone else while you were editing. Reload the page to see the latest version, then make your changes again.';

            return;
        }

        [, $expense, $changed, $markedPaid] = $outcome;

        session()->flash('status', match (true) {
            ! $changed => "No changes were made to {$expense->expense_id}.",
            $markedPaid => "{$expense->expense_id} was updated and marked as paid.",
            default => "{$expense->expense_id} was updated.",
        });

        $this->redirectRoute('expenses.show', $expense, navigate: true);
    }

    public function delete(): void
    {
        $expense = Expense::find($this->expenseId);

        if (! $expense) {
            $this->gone();

            return;
        }

        try {
            // Locks the row, refuses a paid expense, and records who deleted it.
            $expense->deleteUnpaid();
        } catch (\DomainException $e) {
            $this->formError = $e->getMessage();

            return;
        } catch (ModelNotFoundException) {
            $this->gone();

            return;
        }

        session()->flash('status', "Expense {$expense->expense_id} was deleted.");

        $this->redirectRoute('expenses.index', navigate: true);
    }

    public function render()
    {
        // The expense may have been deleted in another tab while this form was open.
        if (! $this->expense) {
            $this->gone();
        }

        return view('livewire.expenses.edit');
    }
}