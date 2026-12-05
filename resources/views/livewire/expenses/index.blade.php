<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            @if ($this->filtersActive)
                Showing {{ $this->expenses->total() }} of {{ $this->totalExpenses }} {{ Str::plural('expense', $this->totalExpenses) }}{{ auth()->user()->isAdmin() ? '' : ' recorded by you' }}
            @else
                {{ $this->totalExpenses }} {{ Str::plural('expense', $this->totalExpenses) }} recorded{{ auth()->user()->isAdmin() ? '' : ' by you' }}
            @endif
        </flux:text>

        <flux:button variant="primary" icon="plus" :href="route('expenses.create')">Add expense</flux:button>
    </div>

    @if ($this->totalExpenses > 0)
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    placeholder="Search by ID or description"
                    aria-label="Search expenses"
                />
            </div>

            <div class="w-full sm:w-52">
                <flux:select wire:model.live="categoryFilter" aria-label="Filter by category">
                    <flux:select.option value="">All categories</flux:select.option>
                    @foreach (\App\Enums\ExpenseCategory::cases() as $category)
                        <flux:select.option :value="$category->value">{{ $category->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full sm:w-40">
                <flux:select wire:model.live="statusFilter" aria-label="Filter by payment status">
                    <flux:select.option value="">All payments</flux:select.option>
                    @foreach (\App\Enums\PaymentStatus::cases() as $status)
                        <flux:select.option :value="$status->value">{{ $status->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full sm:w-44">
                <flux:input wire:model.live="dateFrom" type="date" label="From" aria-label="Expense date from" />
            </div>

            <div class="w-full sm:w-44">
                <flux:input wire:model.live="dateTo" type="date" label="To" aria-label="Expense date to" />
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="sm" wire:click="quickRange('today')">Today</flux:button>
            <flux:button size="sm" wire:click="quickRange('this_month')">This month</flux:button>
            <flux:button size="sm" wire:click="quickRange('last_month')">Last month</flux:button>

            @if ($this->filtersActive)
                <flux:button size="sm" icon="x-mark" wire:click="resetFilters">Reset</flux:button>
            @endif
        </div>
    @endif

    @if ($this->dateRangeInvalid)
        <flux:callout variant="warning" icon="exclamation-triangle"
            heading="The From date is later than the To date, so no expenses can match." />
    @endif

    @if ($this->totalExpenses > 0)
        @php $summary = $this->summary; @endphp

        <div class="flex flex-wrap items-end justify-between gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <div>
                <div class="text-sm text-zinc-500">
                    @if ($this->filtersActive)
                        Total of matching expenses
                    @else
                        Total of {{ auth()->user()->isAdmin() ? 'all expenses' : 'all your expenses' }}
                    @endif
                </div>
                <div class="text-2xl font-semibold">₱{{ number_format($summary['cents'] / 100, 2) }}</div>
            </div>

            <div class="text-sm text-zinc-500 sm:text-right">
                <div>{{ $summary['count'] }} {{ Str::plural('expense', $summary['count']) }}</div>
                @if ($summary['unpaid'] > 0)
                    <div>₱{{ number_format($summary['unpaid'] / 100, 2) }} of this is unpaid</div>
                @endif
            </div>
        </div>
    @endif

    @if ($this->expenses->isEmpty())
        @if ($this->filtersActive)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="magnifying-glass" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No matching expenses</flux:heading>
                <flux:text class="mt-1">Try a different ID, description, category, payment status or dates.</flux:text>
                <flux:button class="mt-4" icon="x-mark" wire:click="resetFilters">Reset search and filters</flux:button>
            </div>
        @else
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="wallet" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No expenses yet</flux:heading>
                <flux:text class="mt-1">Record money spent on laundry, utilities, supplies and more.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" :href="route('expenses.create')">Add expense</flux:button>
            </div>
        @endif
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