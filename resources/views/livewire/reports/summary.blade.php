@php
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);
    $n = fn (int $count, string $word) => $count.' '.Str::plural($word, $count);
@endphp


<div class="space-y-8">
    @if (! $figures)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="Choose a valid period to see this report." />
    @else
        <flux:callout variant="info" icon="information-circle"
            heading="This is a cash summary, not a profit and loss statement.">
            <x-slot name="text">
                It shows the money actually received from services, less the expenses and salaries actually paid within the period.
                It does not include other accounting adjustments, so please do not read the balance as net profit.
            </x-slot>
        </flux:callout>

        @unless ($figures['reconciles'])
            <flux:callout variant="warning" icon="exclamation-triangle"
                heading="Some figures in this period do not add up to their underlying records. Check the income and salary reports before relying on this summary." />
        @endunless

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Service income</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($figures['income']) }}</div>
                <div class="text-xs text-zinc-500">{{ $n($figures['income_count'], 'paid transaction') }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Paid expenses</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($figures['expenses']) }}</div>
                <div class="text-xs text-zinc-500">{{ $n($figures['expenses_count'], 'expense') }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Paid salaries</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($figures['salaries']) }}</div>
                <div class="text-xs text-zinc-500">{{ $n($figures['salaries_count'], 'salary record') }}</div>
            </div>
            <div class="rounded-xl border-2 border-zinc-300 p-4 dark:border-zinc-500">
                <div class="text-sm text-zinc-500">Financial balance</div>
                <div class="mt-1 text-2xl font-semibold {{ $figures['balance'] < 0 ? 'text-red-600 dark:text-red-400' : '' }}">
                    {{ $figures['balance'] < 0 ? '− ' : '' }}{{ $peso(abs($figures['balance'])) }}
                </div>
                <div class="text-xs text-zinc-500">{{ $figures['balance'] < 0 ? 'Shortfall: more paid out than received' : 'Cash received less cash paid out' }}</div>
            </div>
        </div>

        @php
            $sentence = 'How it is calculated: '.$peso($figures['income']).' service income − '.$peso($figures['expenses'])
                .' paid expenses − '.$peso($figures['salaries']).' paid salaries = '
                .($figures['balance'] < 0 ? '− ' : '').$peso(abs($figures['balance'])).'.';
        @endphp

        <flux:text class="text-sm">{{ $sentence }}</flux:text>

        <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
            Service income is counted by the day each transaction was paid. Expenses and salaries are counted by the day they were paid,
            not the day they were spent or their pay period. Unpaid items are not deducted.
        </flux:text>

        @if ($includesToday)
            <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                Salaries are prepared after a pay period ends, so for recent days the balance can look better than it will once those salaries are paid.
            </flux:text>
        @endif

        <div class="grid gap-8 lg:grid-cols-2">
            <div class="space-y-3">
                <flux:heading size="lg">Income breakdown</flux:heading>

                @if ($incomeByCategory->isEmpty())
                    <flux:text class="text-sm">No paid transactions in this period.</flux:text>
                @else
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Service category</th>
                                    <th class="px-4 py-3 text-right font-medium">Services</th>
                                    <th class="px-4 py-3 text-right font-medium">Net amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($incomeByCategory as $row)
                                    <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">{{ $row['name'] }}</td>
                                        <td class="px-4 py-3 text-right">{{ $row['performed'] }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">{{ $peso($row['net']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-zinc-200 bg-zinc-50 font-semibold dark:border-zinc-700 dark:bg-zinc-900">
                                    <td class="px-4 py-3">Total</td>
                                    <td class="px-4 py-3 text-right">{{ $incomeByCategory->sum('performed') }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($incomeByCategory->sum('net')) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </div>

            <div class="space-y-3">
                <flux:heading size="lg">Paid expenses breakdown</flux:heading>

                @if ($expensesByCategory->isEmpty())
                    <flux:text class="text-sm">No expenses were paid in this period.</flux:text>
                @else
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Expense category</th>
                                    <th class="px-4 py-3 text-right font-medium">Expenses</th>
                                    <th class="px-4 py-3 text-right font-medium">Paid</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($expensesByCategory as $row)
                                    <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">{{ $row['label'] }}</td>
                                        <td class="px-4 py-3 text-right">{{ $row['count'] }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium">{{ $peso($row['paid']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-zinc-200 bg-zinc-50 font-semibold dark:border-zinc-700 dark:bg-zinc-900">
                                    <td class="px-4 py-3">Total</td>
                                    <td class="px-4 py-3 text-right">{{ $expensesByCategory->sum('count') }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($expensesByCategory->sum('paid')) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="space-y-3">
            <flux:heading size="lg">Paid salaries breakdown</flux:heading>

            @if ($figures['salaries_count'] === 0)
                <flux:text class="text-sm">No salaries were paid in this period.</flux:text>
            @else
                <dl class="max-w-md space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Basic salary</dt>
                        <dd>{{ $peso($figures['salary_basic']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Commission</dt>
                        <dd>{{ $peso($figures['salary_commission']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Allowance</dt>
                        <dd>{{ $peso($figures['salary_allowance']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Deductions</dt>
                        <dd>− {{ $peso($figures['salary_deductions']) }}</dd>
                    </div>
                    <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-zinc-700">
                        <dt>Paid salaries</dt>
                        <dd>{{ $peso($figures['salaries']) }}</dd>
                    </div>
                </dl>

                <flux:text class="text-sm">Commission is part of the salary, so it is already included in the paid salaries above and is never deducted a second time.</flux:text>
            @endif
        </div>

        <div class="space-y-3">
            <flux:heading size="lg">Not counted as cash in this period</flux:heading>
            <flux:text class="text-sm">These are for information. They are not paid yet, so none of them is in the balance.</flux:text>

            <dl class="max-w-xl space-y-2 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Unpaid expenses spent in this period</dt>
                    <dd class="text-right">{{ $peso($notCounted['unpaid_expenses']['cents']) }} <span class="text-zinc-500">({{ $n($notCounted['unpaid_expenses']['count'], 'expense') }})</span></dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Unpaid salary records with a pay period in these dates</dt>
                    <dd class="text-right">{{ $peso($notCounted['unpaid_salaries']['cents']) }} <span class="text-zinc-500">({{ $n($notCounted['unpaid_salaries']['count'], 'record') }})</span></dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Completed work waiting for payment (as of now)</dt>
                    <dd class="text-right">{{ $peso($notCounted['awaiting_payment']['cents']) }} <span class="text-zinc-500">({{ $n($notCounted['awaiting_payment']['count'], 'transaction') }})</span></dd>
                </div>
            </dl>
        </div>
    @endif
</div>