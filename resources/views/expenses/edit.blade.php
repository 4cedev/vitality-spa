<x-spa.layout :title="'Edit '.$expense->expense_id" :subtitle="$expense->category->label()">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('expenses.show', $expense)">Back to expense details</flux:button>

        <livewire:expenses.edit :expense="$expense" />
    </div>
</x-spa.layout>