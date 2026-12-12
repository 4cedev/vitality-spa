@php
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);
    $byPayment = $basis === 'payment';
    $recordsText = fn (int $n) => $n.' '.Str::plural('expense', $n);
@endphp

<div class="space-y-8">
    @if (! $summary)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="Choose a valid period to see this report." />
    @else
        <div class="flex flex-wrap items-center gap-2">
            <flux:text class="text-sm">Date based on:</flux:text>
            <flux:button size="sm" :variant="! $byPayment ? 'primary' : 'filled'" wire:click="setBasis('expense')">Expense date</flux:button>
            <flux:button size="sm" :variant="$byPayment ? 'primary' : 'filled'" wire:click="setBasis('payment')">Payment date</flux:button>
        </div>

        <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
            @if ($byPayment)
                Showing expenses paid within this period, by the day the money was handed over. Unpaid expenses have no payment date, so they are not included here.
            @else
                Showing expenses by the day the money was spent, whether or not they have been paid yet.
            @endif
        </flux:text>

        @if ($byPayment)
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">Paid in this period</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['paid']) }}</div>
                    <div class="text-xs text-zinc-500">{{ $recordsText($summary['paid_count']) }}</div>
                </div>
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">Expense records paid</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $summary['paid_count'] }}</div>
                </div>
            </div>

            @if ($owed && $owed['count'] > 0)
                <flux:text class="text-sm">
                    Separately, {{ $peso($owed['cents']) }} across {{ $recordsText($owed['count']) }} spent in this period {{ $owed['count'] === 1 ? 'has' : 'have' }} not been paid yet.
                    Switch to the expense date to see {{ $owed['count'] === 1 ? 'it' : 'them' }}.
                </flux:text>
            @endif
        @else
            <div class="grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">Total recorded</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['total']) }}</div>
                    <div class="text-xs text-zinc-500">{{ $recordsText($summary['count']) }}</div>
                </div>
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">Paid</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['paid']) }}</div>
                    <div class="text-xs text-zinc-500">{{ $recordsText($summary['paid_count']) }}</div>
                </div>
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">Unpaid</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['unpaid']) }}</div>
                    <div class="text-xs text-zinc-500">{{ $recordsText($summary['unpaid_count']) }}</div>
                </div>
            </div>
        @endif

        @if ($summary['count'] === 0)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="wallet" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No expenses in this period</flux:heading>
                <flux:text class="mt-1">
                    {{ $byPayment ? 'No expenses were paid within these dates.' : 'No expenses were recorded for these dates.' }} Try a different period.
                </flux:text>
            </div>
        @else
            <div class="space-y-3">
                <flux:heading size="lg">By category</flux:heading>

                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">Category</th>
                                <th class="px-4 py-3 text-right font-medium">Expenses</th>
                                <th class="px-4 py-3 text-right font-medium">Total</th>
                                <th class="px-4 py-3 text-right font-medium">Paid</th>
                                <th class="px-4 py-3 text-right font-medium">Unpaid</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($categories as $row)
                                <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                    <td class="px-4 py-3">{{ $row['label'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ $row['count'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-medium">{{ $peso($row['total']) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($row['paid']) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($row['unpaid']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-zinc-200 bg-zinc-50 font-semibold dark:border-zinc-700 dark:bg-zinc-900">
                                <td class="px-4 py-3">Total</td>
                                <td class="px-4 py-3 text-right">{{ $categories->sum('count') }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($categories->sum('total')) }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($categories->sum('paid')) }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($categories->sum('unpaid')) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:heading size="lg">Expense records</flux:heading>

                    @unless ($byPayment)
                        <div class="flex gap-2">
                            @foreach (['all' => 'All', 'paid' => 'Paid', 'unpaid' => 'Unpaid'] as $key => $label)
                                <flux:button size="sm" :variant="$status === $key ? 'primary' : 'filled'" wire:click="setStatus('{{ $key }}')">{{ $label }}</flux:button>
                            @endforeach
                        </div>
                    @endunless
                </div>

                @if ($records->isEmpty())
                    <flux:text class="text-sm">No {{ $status }} expenses in this period.</flux:text>
                @else
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Expense ID</th>
                                    <th class="px-4 py-3 font-medium">Expense date</th>
                                    <th class="px-4 py-3 font-medium">Category</th>
                                    <th class="px-4 py-3 font-medium">Description</th>
                                    <th class="px-4 py-3 text-right font-medium">Amount</th>
                                    <th class="px-4 py-3 font-medium">Payment</th>
                                    <th class="px-4 py-3 font-medium">Payment date</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($records as $expense)
                                    <tr wire:key="expense-{{ $expense->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">
                                            <a href="{{ route('expenses.show', $expense) }}" class="font-medium underline">{{ $expense->expense_id }}</a>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">{{ $expense->expense_date->format('M j, Y') }}</td>
                                        <td class="px-4 py-3">{{ $expense->category->label() }}</td>
                                        <td class="max-w-xs break-words px-4 py-3">{{ $expense->description }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">₱{{ number_format($expense->amount, 2) }}</td>
                                        <td class="px-4 py-3">
                                            <flux:badge :color="$expense->payment_status->value === 'paid' ? 'green' : 'amber'">{{ $expense->payment_status->label() }}</flux:badge>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">
                                            @if ($expense->payment_date)
                                                {{ $expense->payment_date->format('M j, Y') }}
                                            @else
                                                <span class="text-zinc-400">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <flux:pagination :paginator="$records" />
                @endif
            </div>
        @endif
    @endif
</div>