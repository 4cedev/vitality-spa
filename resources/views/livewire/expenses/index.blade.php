<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            {{ $this->totalExpenses }} {{ Str::plural('expense', $this->totalExpenses) }} recorded{{ auth()->user()->isAdmin() ? '' : ' by you' }}
        </flux:text>

        <flux:button variant="primary" icon="plus" :href="route('expenses.create')">Add expense</flux:button>
    </div>

    @if ($this->expenses->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
            <flux:icon name="wallet" class="mx-auto mb-3 size-10 text-zinc-400" />
            <flux:heading size="lg">No expenses yet</flux:heading>
            <flux:text class="mt-1">Record money spent on laundry, utilities, supplies and more.</flux:text>
            <flux:button variant="primary" icon="plus" class="mt-4" :href="route('expenses.create')">Add expense</flux:button>
        </div>
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Expense ID</th>
                        <th class="px-4 py-3 font-medium">Expense Date</th>
                        <th class="px-4 py-3 font-medium">Category</th>
                        <th class="px-4 py-3 font-medium">Description</th>
                        <th class="px-4 py-3 text-right font-medium">Amount</th>
                        <th class="px-4 py-3 font-medium">Payment</th>
                        <th class="px-4 py-3 font-medium">Recorded By</th>
                        <th class="px-4 py-3 font-medium">Date Created</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->expenses as $expense)
                        <tr wire:key="expense-{{ $expense->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 font-medium">{{ $expense->expense_id }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $expense->expense_date->format('M j, Y') }}</td>
                            <td class="px-4 py-3">{{ $expense->category->label() }}</td>
                            <td class="max-w-xs break-words px-4 py-3">{{ $expense->description }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium">₱{{ number_format($expense->amount, 2) }}</td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$expense->payment_status->value === 'paid' ? 'green' : 'amber'">
                                    {{ $expense->payment_status->label() }}
                                </flux:badge>
                                @if ($expense->payment_date)
                                    <div class="mt-1 text-xs text-zinc-500">{{ $expense->payment_date->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $expense->recorder->name }}</td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ $expense->created_at->format('M j, Y') }}
                                <div class="text-xs text-zinc-500">{{ $expense->created_at->format('g:i A') }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-2">
                                    <flux:button size="sm" icon="eye" :href="route('expenses.show', $expense)">View</flux:button>

                                    @can('admin')
                                        <flux:button size="sm" icon="pencil-square" :href="route('expenses.edit', $expense)">Edit</flux:button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <flux:pagination :paginator="$this->expenses" />
    @endif
</div>