<x-spa.layout title="Transactions" subtitle="Customer visits and group orders">
    <div class="space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        @if (session('error'))
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="session('error')" />
        @endif

        <div class="flex items-center justify-between gap-4">
            <flux:text>Showing the 10 most recent transactions. The full list with search comes in Task 8.</flux:text>
            <flux:button variant="primary" icon="plus" :href="route('transactions.create')">New transaction</flux:button>
        </div>

        @if ($recent->isEmpty())
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="clipboard-document-list" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No transactions yet</flux:heading>
                <flux:text class="mt-1">Start one when a customer arrives or an appointment is booked.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" :href="route('transactions.create')">New transaction</flux:button>
            </div>
        @else
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Transaction ID</th>
                            <th class="px-4 py-3 font-medium">Primary Customer</th>
                            <th class="px-4 py-3 font-medium">Type</th>
                            <th class="px-4 py-3 font-medium">Recorded</th>
                            <th class="px-4 py-3 font-medium">Services</th>
                            <th class="px-4 py-3 text-right font-medium">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recent as $transaction)
                            <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                <td class="px-4 py-3 font-medium">{{ $transaction->transaction_id }}</td>
                                <td class="px-4 py-3">{{ $transaction->primary_customer_name }}</td>
                                <td class="px-4 py-3">{{ $transaction->transaction_type->label() }}</td>
                                <td class="px-4 py-3">{{ $transaction->transacted_at->format('M j, g:i A') }}</td>
                                <td class="px-4 py-3">{{ $transaction->details_count }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end">
                                        <flux:button size="sm" icon="eye" :href="route('transactions.show', $transaction)">Open</flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-spa.layout>