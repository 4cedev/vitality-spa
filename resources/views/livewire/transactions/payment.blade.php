@php
    $isOpen = $transaction->isOpen();
    $net = number_format($transaction->net_amount, 2);
@endphp

<div class="space-y-4 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
    <flux:heading size="lg">Payment</flux:heading>

    @if ($error)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$error" />
    @endif

    <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
        <div>
            <dt class="text-zinc-500">{{ $isOpen ? 'Amount due' : 'Amount paid' }}</dt>
            <dd class="mt-1 text-xl font-semibold">₱{{ $net }}</dd>
        </div>
        <div>
            <dt class="text-zinc-500">Payment status</dt>
            <dd class="mt-1">
                <flux:badge :color="$isOpen ? 'amber' : 'green'">{{ $transaction->payment_status->label() }}</flux:badge>
            </dd>
        </div>
    </dl>

    @if (! $isOpen)
        <flux:callout variant="success" icon="check-circle" heading="Payment received.">
            <x-slot name="text">
                {{ $transaction->paid_at?->format('F j, Y, g:i A') }}
                @if ($transaction->receiver)
                    · received by {{ $transaction->receiver->name }}
                @endif
            </x-slot>
        </flux:callout>
    @elseif ($this->blocker)
        <flux:callout variant="warning" icon="clock" :heading="$this->blocker" />
    @else
        <div>
            <flux:button variant="primary" icon="banknotes"
                wire:click="markPaid('{{ $transaction->net_amount }}')"
                wire:confirm="Record payment of ₱{{ $net }} from {{ $transaction->primary_customer_name }}? This cannot be undone."
                wire:loading.attr="disabled" wire:target="markPaid">
                Record payment of ₱{{ $net }}
            </flux:button>
        </div>
    @endif
</div>