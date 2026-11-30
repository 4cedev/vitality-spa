<x-spa.layout :title="'Edit '.$expense->expense_id" :subtitle="$expense->category->label()">
    <div class="space-y-4">
        <flux:button icon="arrow-left" :href="route('expenses.show', $expense)">Back to expense details</flux:button>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:text>The edit form is built in Task 5.</flux:text>
        </div>
    </div>
</x-spa.layout>