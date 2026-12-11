@php
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);

    $awaitingText = null;

    if ($awaiting && $awaiting['transactions'] > 0) {
        $count = $awaiting['transactions'];
        $awaitingText = $peso($awaiting['net']).' of completed work in '.$count.' '.Str::plural('transaction', $count)
            .' is waiting for payment right now. It counts as income once the '.Str::plural('transaction', $count).' '.($count === 1 ? 'is' : 'are').' paid.';
    }
@endphp

<div class="space-y-8">
    @if (! $summary)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="Choose a valid period to see this report." />
    @else
        @unless ($summary['reconciles'])
            <flux:callout variant="warning" icon="exclamation-triangle"
                heading="The completed services in this period do not add up to the transaction totals. Check the transactions before relying on these figures." />
        @endunless

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Completed and paid transactions</div>
                <div class="mt-1 text-2xl font-semibold">{{ $summary['transactions'] }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Service sales (before discounts)</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['gross']) }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Discounts given</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['discount']) }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Net service income</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['net']) }}</div>
            </div>
        </div>

        <div class="flex flex-wrap gap-x-8 gap-y-1 text-sm text-zinc-600 dark:text-zinc-400">
            <span>Services performed: <strong>{{ $summary['performed'] }}</strong></span>
            <span>Commission earned (30% of net): <strong>{{ $peso($summary['commission']) }}</strong></span>
        </div>

        @if ($awaitingText)
            <flux:text class="text-sm">{{ $awaitingText }}</flux:text>
        @endif

        @if ($summary['transactions'] === 0)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="banknotes" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No paid transactions in this period</flux:heading>
                <flux:text class="mt-1">Income is counted when a transaction is paid. Try a different period.</flux:text>
            </div>
        @else
            @foreach ([
                ['By service category', $categories, false, false],
                ['By service', $services, true, false],
                ['By employee', $employees, false, true],
            ] as [$heading, $rows, $showCategory, $isEmployee])
                <div class="space-y-3">
                    <flux:heading size="lg">{{ $heading }}</flux:heading>

                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">{{ $isEmployee ? 'Employee' : ($showCategory ? 'Service' : 'Category') }}</th>
                                    @if ($showCategory)
                                        <th class="px-4 py-3 font-medium">Category</th>
                                    @endif
                                    <th class="px-4 py-3 text-right font-medium">Services</th>
                                    @unless ($isEmployee)
                                        <th class="px-4 py-3 text-right font-medium">Sales</th>
                                        <th class="px-4 py-3 text-right font-medium">Discounts</th>
                                    @endunless
                                    <th class="px-4 py-3 text-right font-medium">Net amount</th>
                                    <th class="px-4 py-3 text-right font-medium">Commission</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">
                                            {{ $row['name'] ?? ($isEmployee ? 'Unassigned' : '') }}
                                            @if ($row['code'])
                                                <span class="text-zinc-500">({{ $row['code'] }})</span>
                                            @endif
                                        </td>
                                        @if ($showCategory)
                                            <td class="px-4 py-3">{{ $row['category'] }}</td>
                                        @endif
                                        <td class="px-4 py-3 text-right">{{ $row['performed'] }}</td>
                                        @unless ($isEmployee)
                                            <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($row['gross']) }}</td>
                                            <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($row['discount']) }}</td>
                                        @endunless
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">{{ $peso($row['net']) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($row['commission']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-zinc-200 bg-zinc-50 font-semibold dark:border-zinc-700 dark:bg-zinc-900">
                                    <td class="px-4 py-3" @if ($showCategory) colspan="2" @endif>Total</td>
                                    <td class="px-4 py-3 text-right">{{ $rows->sum('performed') }}</td>
                                    @unless ($isEmployee)
                                        <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($rows->sum('gross')) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($rows->sum('discount')) }}</td>
                                    @endunless
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($rows->sum('net')) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($rows->sum('commission')) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            @endforeach

            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:heading size="lg">Details</flux:heading>

                    <div class="flex gap-2">
                        <flux:button size="sm" :variant="$detail === 'transactions' ? 'primary' : 'filled'" wire:click="setDetail('transactions')">Transactions</flux:button>
                        <flux:button size="sm" :variant="$detail === 'services' ? 'primary' : 'filled'" wire:click="setDetail('services')">Service lines</flux:button>
                    </div>
                </div>

                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    @if ($detail === 'services')
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Transaction</th>
                                    <th class="px-4 py-3 font-medium">Paid on</th>
                                    <th class="px-4 py-3 font-medium">Customer</th>
                                    <th class="px-4 py-3 font-medium">Service</th>
                                    <th class="px-4 py-3 font-medium">Category</th>
                                    <th class="px-4 py-3 font-medium">Employee</th>
                                    <th class="px-4 py-3 text-right font-medium">Price</th>
                                    <th class="px-4 py-3 text-right font-medium">Discount</th>
                                    <th class="px-4 py-3 text-right font-medium">Net</th>
                                    <th class="px-4 py-3 text-right font-medium">Commission</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($details as $line)
                                    <tr wire:key="line-{{ $line->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">
                                            <a href="{{ route('transactions.show', $line->transaction) }}" class="font-medium underline">{{ $line->transaction->transaction_id }}</a>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">
                                            {{ $line->transaction->paid_at->format('M j, Y') }}
                                            <div class="text-xs text-zinc-500">{{ $line->transaction->paid_at->format('g:i A') }}</div>
                                        </td>
                                        <td class="px-4 py-3">{{ $line->transaction->primary_customer_name }}</td>
                                        <td class="px-4 py-3">
                                            {{ $line->service->service_name }}
                                            <span class="text-zinc-500">({{ $line->service->service_id }})</span>
                                        </td>
                                        <td class="px-4 py-3">{{ $line->service->category->category_name }}</td>
                                        <td class="px-4 py-3">{{ $line->employee?->full_name ?? 'Unassigned' }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($line->service_price, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($line->discount_amount, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">₱{{ number_format($line->net_amount, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($line->commission, 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Transaction</th>
                                    <th class="px-4 py-3 font-medium">Paid on</th>
                                    <th class="px-4 py-3 font-medium">Customer</th>
                                    <th class="px-4 py-3 font-medium">Type</th>
                                    <th class="px-4 py-3 text-right font-medium">Customers</th>
                                    <th class="px-4 py-3 text-right font-medium">Services</th>
                                    <th class="px-4 py-3 text-right font-medium">Sales</th>
                                    <th class="px-4 py-3 text-right font-medium">Discount</th>
                                    <th class="px-4 py-3 text-right font-medium">Net</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($details as $transaction)
                                    <tr wire:key="tx-{{ $transaction->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">
                                            <a href="{{ route('transactions.show', $transaction) }}" class="font-medium underline">{{ $transaction->transaction_id }}</a>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">
                                            {{ $transaction->paid_at->format('M j, Y') }}
                                            <div class="text-xs text-zinc-500">{{ $transaction->paid_at->format('g:i A') }}</div>
                                        </td>
                                        <td class="px-4 py-3">{{ $transaction->primary_customer_name }}</td>
                                        <td class="px-4 py-3">{{ $transaction->transaction_type->label() }}</td>
                                        <td class="px-4 py-3 text-right">{{ $transaction->number_of_customers }}</td>
                                        <td class="px-4 py-3 text-right">{{ $transaction->completed_count }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($transaction->total_amount, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($transaction->discount_amount, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">₱{{ number_format($transaction->net_amount, 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>

                <flux:pagination :paginator="$details" />
            </div>
        @endif
    @endif
</div>