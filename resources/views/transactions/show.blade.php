@php $transaction->loadMissing('creator'); @endphp

<x-spa.layout :title="$transaction->transaction_id" :subtitle="$transaction->primary_customer_name">
    <div class="max-w-3xl space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        @if (session('error'))
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="session('error')" />
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button icon="arrow-left" :href="route('transactions.index')">Back to Transactions</flux:button>

            @if ($transaction->details()->doesntExist() && (auth()->user()->isAdmin() || $transaction->created_by === auth()->id()))
                <livewire:transactions.discard :transaction="$transaction" />
            @endif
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
                <div>
                    <dt class="text-zinc-500">Recorded by</dt>
                    <dd class="mt-1">{{ $transaction->creator->name }}</dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-2">Services</flux:heading>

            @if ($transaction->details()->doesntExist())
                <flux:text>No services have been added yet. Adding services is built in Task 3.</flux:text>
            @endif
        </div>
    </div>
</x-spa.layout>