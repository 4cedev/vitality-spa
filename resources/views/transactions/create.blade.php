<x-spa.layout title="New Transaction" subtitle="Record a customer visit or group order">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('transactions.index')">Back to Transactions</flux:button>

        <livewire:transactions.create />
    </div>
</x-spa.layout>