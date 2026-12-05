@php $expense->loadMissing('recorder'); @endphp

<x-spa.layout :title="$expense->expense_id" :subtitle="$expense->category->label()">
    <div class="max-w-3xl space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button icon="arrow-left" :href="route('expenses.index')">Back to Expenses</flux:button>

            @can('admin')
                <flux:button variant="primary" icon="pencil-square" :href="route('expenses.edit', $expense)">Edit</flux:button>
            @endcan
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">Expense information</flux:heading>

            <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-zinc-500">Expense ID</dt>
                    <dd class="mt-1 font-medium">{{ $expense->expense_id }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Amount</dt>
                    <dd class="mt-1 text-xl font-semibold">₱{{ number_format($expense->amount, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Expense date</dt>
                    <dd class="mt-1">{{ $expense->expense_date->format('F j, Y') }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Category</dt>
                    <dd class="mt-1">{{ $expense->category->label() }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-zinc-500">Description</dt>
                    <dd class="mt-1 whitespace-pre-line break-words">{{ $expense->description }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment status</dt>
                    <dd class="mt-1">
                        <flux:badge :color="$expense->payment_status->value === 'paid' ? 'green' : 'amber'">
                            {{ $expense->payment_status->label() }}
                        </flux:badge>
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment date</dt>
                    <dd class="mt-1">
                        @if ($expense->payment_date)
                            {{ $expense->payment_date->format('F j, Y') }}
                        @else
                            <span class="text-zinc-400">Not paid yet</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Recorded by</dt>
                    <dd class="mt-1">{{ $expense->recorder->name }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Date created</dt>
                    <dd class="mt-1">{{ $expense->created_at->format('F j, Y, g:i A') }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Last updated</dt>
                    <dd class="mt-1">{{ $expense->updated_at->format('F j, Y, g:i A') }}</dd>
                </div>
            </dl>
        </div>
    </div>
</x-spa.layout>