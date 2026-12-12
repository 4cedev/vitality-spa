@php
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);
    $byPayment = $basis === 'payment';
    $recordsText = fn (int $n) => $n.' '.Str::plural('record', $n);
@endphp

<div class="space-y-8">
    @if (! $summary)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="Choose a valid period to see this report." />
    @else
        @unless ($summary['reconciles'])
            <flux:callout variant="warning" icon="exclamation-triangle"
                heading="The saved net salaries in this period do not add up to their basic salary, commission, allowance and deductions. Check the salary records before relying on these figures." />
        @endunless

        <div class="flex flex-wrap items-center gap-2">
            <flux:text class="text-sm">Show salary records by:</flux:text>
            <flux:button size="sm" :variant="! $byPayment ? 'primary' : 'filled'" wire:click="setBasis('period')">Pay period</flux:button>
            <flux:button size="sm" :variant="$byPayment ? 'primary' : 'filled'" wire:click="setBasis('payment')">Payment date</flux:button>
        </div>

        <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
            @if ($byPayment)
                Showing paid salary records whose payment date is within this period. Unpaid records have no payment date, so they are not included here.
            @else
                Showing salary records whose pay period overlaps this period, whether or not they have been paid yet.
            @endif
        </flux:text>

        <div class="grid gap-4 sm:grid-cols-3">
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="text-sm text-zinc-500">Total net salary</div>
                <div class="mt-1 text-2xl font-semibold">{{ $peso($summary['net']) }}</div>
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

        @if ($summary['count'] === 0)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="banknotes" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No salary records in this period</flux:heading>
                <flux:text class="mt-1">
                    {{ $byPayment ? 'No salaries were paid within these dates.' : 'No salary records have a pay period in these dates.' }} Try a different period.
                </flux:text>
            </div>
        @else
            <div class="space-y-3">
                <flux:heading size="lg">Salary components</flux:heading>

                <dl class="max-w-md space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Basic salary</dt>
                        <dd>{{ $peso($summary['basic']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Commission</dt>
                        <dd>{{ $peso($summary['commission']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Allowance</dt>
                        <dd>{{ $peso($summary['allowance']) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Deductions</dt>
                        <dd>− {{ $peso($summary['deductions']) }}</dd>
                    </div>
                    <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-zinc-700">
                        <dt>Net salary</dt>
                        <dd>{{ $peso($summary['net']) }}</dd>
                    </div>
                </dl>
            </div>

            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:heading size="lg">Salary records</flux:heading>

                    @unless ($byPayment)
                        <div class="flex gap-2">
                            @foreach (['all' => 'All', 'paid' => 'Paid', 'unpaid' => 'Unpaid'] as $key => $label)
                                <flux:button size="sm" :variant="$status === $key ? 'primary' : 'filled'" wire:click="setStatus('{{ $key }}')">{{ $label }}</flux:button>
                            @endforeach
                        </div>
                    @endunless
                </div>

                @if ($records->isEmpty())
                    <flux:text class="text-sm">No {{ $status }} salary records in this period.</flux:text>
                @else
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Salary ID</th>
                                    <th class="px-4 py-3 font-medium">Employee</th>
                                    <th class="px-4 py-3 font-medium">Pay period</th>
                                    <th class="px-4 py-3 text-right font-medium">Basic</th>
                                    <th class="px-4 py-3 text-right font-medium">Commission</th>
                                    <th class="px-4 py-3 text-right font-medium">Allowance</th>
                                    <th class="px-4 py-3 text-right font-medium">Deductions</th>
                                    <th class="px-4 py-3 text-right font-medium">Net salary</th>
                                    <th class="px-4 py-3 font-medium">Payment</th>
                                    <th class="px-4 py-3 font-medium">Payment date</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($records as $record)
                                    <tr wire:key="salary-{{ $record->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                        <td class="px-4 py-3">
                                            <a href="{{ route('salaries.show', $record) }}" class="font-medium underline">{{ $record->salary_id }}</a>
                                        </td>
                                        <td class="px-4 py-3">
                                            {{ $record->employee->full_name }}
                                            <div class="text-xs text-zinc-500">{{ $record->employee->employee_id }}</div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">{{ $record->periodLabel() }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($record->basic_salary, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($record->total_commission, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($record->allowance, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right">₱{{ number_format($record->deductions, 2) }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold">₱{{ number_format($record->net_salary, 2) }}</td>
                                        <td class="px-4 py-3">
                                            <flux:badge :color="$record->isPaid() ? 'green' : 'amber'">{{ $record->payment_status->label() }}</flux:badge>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3">
                                            @if ($record->payment_date)
                                                {{ $record->payment_date->format('M j, Y') }}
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