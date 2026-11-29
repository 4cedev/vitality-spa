@php $transaction->loadMissing('creator', 'receiver'); @endphp

<x-spa.layout :title="$transaction->transaction_id" :subtitle="$transaction->primary_customer_name">
    <div class="max-w-4xl space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        @if (session('error'))
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="session('error')" />
        @endif

        <div>
            <flux:button icon="arrow-left" :href="route('transactions.index')">Back to Transactions</flux:button>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">Transaction information</flux:heading>

            <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-zinc-500">Transaction ID</dt>
                    <dd class="mt-1 font-medium">{{ $transaction->transaction_id }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Primary customer</dt>
                    <dd class="mt-1 font-medium">{{ $transaction->primary_customer_name }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Transaction type</dt>
                    <dd class="mt-1">{{ $transaction->transaction_type->label() }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Number of customers</dt>
                    <dd class="mt-1">{{ $transaction->number_of_customers }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Recorded</dt>
                    <dd class="mt-1">{{ $transaction->transacted_at->format('F j, Y, g:i A') }}</dd>
                </div>
                @if ($transaction->scheduled_at)
                    <div>
                        <dt class="text-zinc-500">Scheduled for</dt>
                        <dd class="mt-1">{{ $transaction->scheduled_at->format('F j, Y, g:i A') }}</dd>
                    </div>
                @endif
                <div>
                    <dt class="text-zinc-500">Service location</dt>
                    <dd class="mt-1">{{ $transaction->service_location->label() }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment status</dt>
                    <dd class="mt-1">
                        <flux:badge :color="$transaction->payment_status->value === 'paid' ? 'green' : 'amber'">
                            {{ $transaction->payment_status->label() }}
                        </flux:badge>
                    </dd>
                </div>
                @if ($transaction->paid_at)
                    <div>
                        <dt class="text-zinc-500">Paid on</dt>
                        <dd class="mt-1">{{ $transaction->paid_at->format('F j, Y, g:i A') }}</dd>
                    </div>
                    @if ($transaction->receiver)
                        <div>
                            <dt class="text-zinc-500">Payment received by</dt>
                            <dd class="mt-1">{{ $transaction->receiver->name }}</dd>
                        </div>
                    @endif
                @endif
                <div>
                    <dt class="text-zinc-500">Recorded by</dt>
                    <dd class="mt-1">{{ $transaction->creator->name }}</dd>
                </div>
            </dl>
        </div>

        <livewire:transactions.service-lines :transaction="$transaction" />
        <livewire:transactions.payment :transaction="$transaction" />
    </div>
</x-spa.layout>