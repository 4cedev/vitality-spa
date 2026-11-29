<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif
    @if (session('error'))
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="session('error')" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            @if ($this->filtersActive)
                Showing {{ $this->transactions->total() }} of {{ $this->totalTransactions }}
                {{ Str::plural('transaction', $this->totalTransactions) }}
            @else
                {{ $this->totalTransactions }} {{ Str::plural('transaction', $this->totalTransactions) }} recorded
            @endif
        </flux:text>

        <flux:button variant="primary" icon="plus" :href="route('transactions.create')">New transaction</flux:button>
    </div>

    @if ($this->totalTransactions > 0)
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    placeholder="Search by ID or customer name"
                    aria-label="Search transactions"
                />
            </div>

            <div class="w-full sm:w-40">
                <flux:select wire:model.live="typeFilter" aria-label="Filter by transaction type">
                    <flux:select.option value="">All types</flux:select.option>
                    @foreach (\App\Enums\TransactionType::cases() as $type)
                        <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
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
                <flux:input wire:model.live="dateFrom" type="date" label="From" aria-label="Recorded from date" />
            </div>

            <div class="w-full sm:w-44">
                <flux:input wire:model.live="dateTo" type="date" label="To" aria-label="Recorded to date" />
            </div>

            <flux:button icon="calendar" wire:click="filterToday">Today</flux:button>

            @if ($this->filtersActive)
                <flux:button icon="x-mark" wire:click="resetFilters">Reset</flux:button>
            @endif
        </div>
    @endif

    @if ($this->dateRangeInvalid)
        <flux:callout variant="warning" icon="exclamation-triangle"
            heading="The From date is later than the To date, so no transactions can match." />
    @endif

    @if ($this->transactions->isEmpty())
        @if ($this->filtersActive)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="magnifying-glass" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No matching transactions</flux:heading>
                <flux:text class="mt-1">Try a different ID, customer name, type, payment status or date.</flux:text>
                <flux:button class="mt-4" icon="x-mark" wire:click="resetFilters">Reset search and filters</flux:button>
            </div>
        @else
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="clipboard-document-list" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No transactions yet</flux:heading>
                <flux:text class="mt-1">Start one when a customer arrives or an appointment is booked.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" :href="route('transactions.create')">New transaction</flux:button>
            </div>
        @endif
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Transaction ID</th>
                        <th class="px-4 py-3 font-medium">Date</th>
                        <th class="px-4 py-3 font-medium">Type</th>
                        <th class="px-4 py-3 font-medium">Primary Customer</th>
                        <th class="px-4 py-3 text-right font-medium">Customers</th>
                        <th class="px-4 py-3 text-right font-medium">Net Amount</th>
                        <th class="px-4 py-3 font-medium">Payment</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->transactions as $transaction)
                        @php
                            $paid = $transaction->payment_status === \App\Enums\PaymentStatus::Paid;

                            // What is holding an unpaid transaction up, at a glance.
                            $note = $paid ? null : match (true) {
                                $transaction->details_count === 0 => 'No services yet',
                                $transaction->open_count > 0 => $transaction->open_count.' '.Str::plural('service', $transaction->open_count).' not finished',
                                $transaction->completed_count === 0 => 'All services cancelled',
                                default => 'Ready for payment',
                            };
                        @endphp

                        <tr wire:key="transaction-{{ $transaction->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 font-medium">{{ $transaction->transaction_id }}</td>
                            <td class="px-4 py-3">
                                {{ $transaction->transacted_at->format('M j, Y') }}
                                <div class="text-xs text-zinc-500">{{ $transaction->transacted_at->format('g:i A') }}</div>
                            </td>
                            <td class="px-4 py-3">
                                {{ $transaction->transaction_type->label() }}
                                @if ($transaction->scheduled_at)
                                    <div class="text-xs text-zinc-500">For {{ $transaction->scheduled_at->format('M j, g:i A') }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $transaction->primary_customer_name }}</td>
                            <td class="px-4 py-3 text-right">{{ $transaction->number_of_customers }}</td>
                            <td class="px-4 py-3 text-right font-medium">₱{{ number_format($transaction->net_amount, 2) }}</td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$paid ? 'green' : 'amber'">{{ $transaction->payment_status->label() }}</flux:badge>
                                <div class="mt-1 text-xs text-zinc-500">
                                    @if ($paid)
                                        {{ $transaction->paid_at?->format('M j, g:i A') }}
                                    @else
                                        {{ $note }}
                                    @endif
                                </div>
                            </td>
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

        <flux:pagination :paginator="$this->transactions" />
    @endif
</div>