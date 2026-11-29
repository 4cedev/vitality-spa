<?php

namespace App\Livewire\Transactions;

use App\Models\ServiceTransaction;
use Livewire\Component;

class Discard extends Component
{
    public ServiceTransaction $transaction;

    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function mount(ServiceTransaction $transaction): void
    {
        $this->transaction = $transaction;
    }

    public function discard(): void
    {
        $this->transaction->refresh();

        // Only the person who started it, or an Administrator, may discard it.
        $user = auth()->user();
        abort_unless($user->isAdmin() || $this->transaction->created_by === $user->id, 403);

        // A transaction that already has services is a real record and is never discarded.
        if ($this->transaction->details()->exists()) {
            session()->flash('error', "{$this->transaction->transaction_id} already has services and cannot be discarded.");
            $this->redirectRoute('transactions.show', $this->transaction, navigate: true);

            return;
        }

        $id = $this->transaction->transaction_id;
        $this->transaction->delete();

        session()->flash('status', "Transaction {$id} was discarded.");
        $this->redirectRoute('transactions.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.transactions.discard');
    }
}