<?php

namespace App\Livewire\Transactions;

use App\Models\ServiceTransaction;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class Payment extends Component
{
    public ServiceTransaction $transaction;

    public ?string $error = null;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function mount(ServiceTransaction $transaction): void
    {
        $this->transaction = $transaction;
    }

    // The service lines announce every change, so this panel re-checks itself.
    #[On('transaction-changed')]
    public function refreshPayment(): void
    {
        $this->error = null;
    }

    #[Computed]
    public function blocker(): ?string
    {
        return $this->transaction->paymentBlocker();
    }

    public function markPaid(string $expectedNet): void
    {
        $this->error = null;
        $this->transaction->refresh();

        try {
            $this->transaction->recordPayment(auth()->user(), $expectedNet);
        } catch (\DomainException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->flash('status', 'Payment of ₱'.number_format((float) $this->transaction->net_amount, 2)
            ." for {$this->transaction->transaction_id} was recorded.");

        // A full reload so the information card and the locked services update too.
        $this->redirectRoute('transactions.show', $this->transaction, navigate: true);
    }

    public function render()
    {
        // Always show the saved values, including changes made by someone else.
        $this->transaction->refresh();
        $this->transaction->loadMissing('receiver');

        return view('livewire.transactions.payment');
    }
}