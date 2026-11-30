<x-spa.layout title="Add Expense" subtitle="Record money spent by the spa">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('expenses.index')">Back to Expenses</flux:button>

        <livewire:expenses.create />
    </div>
</x-spa.layout>