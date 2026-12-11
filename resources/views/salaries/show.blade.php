@php
    $salary->loadMissing('employee', 'preparer', 'payer');

    $limit = 100;
    $lines = \App\Support\SalaryCalculator::lines($salary->employee, $salary->pay_period_start, $salary->pay_period_end)
        ->limit($limit)
        ->get();

    // The services behind the commission, found again from the saved transactions.
    try {
        $check = \App\Support\SalaryCalculator::calculate($salary->employee, $salary->pay_period_start, $salary->pay_period_end, 0);
    } catch (\DomainException) {
        $check = null;
    }

    $savedCents = \App\Support\Money::cents($salary->total_commission);
    $serviceCount = $check?->serviceCount ?? $lines->count();
    $matches = $check !== null && $check->commissionCents === $savedCents;

    $earnings = \App\Support\Money::cents($salary->basic_salary) + $savedCents + \App\Support\Money::cents($salary->allowance);
    $days = \App\Support\SalaryCalculator::periodDays($salary->pay_period_start, $salary->pay_period_end);
@endphp

<x-spa.layout :title="$salary->salary_id" :subtitle="$salary->employee->full_name">
    <div class="max-w-4xl space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        @if (session('error'))
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="session('error')" />
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button icon="arrow-left" :href="route('salaries.index')">Back to Salary Records</flux:button>

            @unless ($salary->isPaid())
                <flux:button variant="primary" icon="pencil-square" :href="route('salaries.edit', $salary)">Edit</flux:button>
            @endunless
        </div>

        @unless ($matches)
            <flux:callout variant="warning" icon="exclamation-triangle"
                heading="The services found for this period do not add up to the commission saved on this record. The saved figure is the one that counts. Check the transactions below."
            />
        @endunless

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">Salary breakdown</flux:heading>

            <dl class="max-w-md space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt class="text-zinc-500">Basic salary</dt>
                    <dd>₱{{ number_format($salary->basic_salary, 2) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-zinc-500">Commission ({{ $serviceCount }} {{ Str::plural('service', $serviceCount) }}, 30% of net)</dt>
                    <dd>₱{{ number_format($salary->total_commission, 2) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-zinc-500">Allowance</dt>
                    <dd>₱{{ number_format($salary->allowance, 2) }}</dd>
                </div>
                <div class="flex justify-between border-t border-zinc-200 pt-2 dark:border-zinc-700">
                    <dt class="text-zinc-500">Total earnings</dt>
                    <dd>₱{{ number_format($earnings / 100, 2) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-zinc-500">Deductions</dt>
                    <dd>− ₱{{ number_format($salary->deductions, 2) }}</dd>
                </div>
                <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-zinc-700">
                    <dt>Net salary</dt>
                    <dd>₱{{ number_format($salary->net_salary, 2) }}</dd>
                </div>
            </dl>
        </div>

        <livewire:salaries.payment :record="$salary" />

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">Record information</flux:heading>

            <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-zinc-500">Salary ID</dt>
                    <dd class="mt-1 font-medium">{{ $salary->salary_id }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Employee</dt>
                    <dd class="mt-1">
                        <a href="{{ route('employees.show', $salary->employee) }}" class="font-medium underline">{{ $salary->employee->full_name }}</a>
                        <span class="text-zinc-500">({{ $salary->employee->employee_id }}) · {{ $salary->employee->job_title }}</span>
                    </dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-zinc-500">Pay period</dt>
                    <dd class="mt-1">{{ $salary->periodLabel() }} ({{ $days }} {{ Str::plural('day', $days) }})</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment status</dt>
                    <dd class="mt-1">
                        <flux:badge :color="$salary->isPaid() ? 'green' : 'amber'">{{ $salary->payment_status->label() }}</flux:badge>
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment date</dt>
                    <dd class="mt-1">
                        @if ($salary->payment_date)
                            {{ $salary->payment_date->format('F j, Y') }}
                        @else
                            <span class="text-zinc-400">Not paid yet</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Payment recorded by</dt>
                    <dd class="mt-1">
                        @if ($salary->payer)
                            {{ $salary->payer->name }}
                        @else
                            <span class="text-zinc-400">—</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Prepared by</dt>
                    <dd class="mt-1">{{ $salary->preparer->name }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Date prepared</dt>
                    <dd class="mt-1">{{ $salary->created_at->format('F j, Y, g:i A') }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Last updated</dt>
                    <dd class="mt-1">{{ $salary->updated_at->format('F j, Y, g:i A') }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-zinc-500">Notes</dt>
                    <dd class="mt-1 whitespace-pre-line break-words">
                        @if (filled($salary->notes))
                            {{ $salary->notes }}
                        @else
                            <span class="text-zinc-400">No notes</span>
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-1">Services behind the commission</flux:heading>
            <flux:text class="mb-4 text-sm">Completed services in transactions paid within the pay period, in the order they were paid.</flux:text>

            @if ($lines->isEmpty())
                <flux:text class="text-sm">No completed services in transactions paid within this period.</flux:text>
            @else
                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-2 font-medium">Transaction</th>
                                <th class="px-4 py-2 font-medium">Paid on</th>
                                <th class="px-4 py-2 font-medium">Service</th>
                                <th class="px-4 py-2 text-right font-medium">Net amount</th>
                                <th class="px-4 py-2 text-right font-medium">Commission</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                    <td class="px-4 py-2">
                                        <a href="{{ route('transactions.show', $line->transaction) }}" class="underline">{{ $line->transaction->transaction_id }}</a>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-2">{{ $line->transaction->paid_at->format('M j, Y, g:i A') }}</td>
                                    <td class="px-4 py-2">{{ $line->service->service_name }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right">₱{{ number_format($line->net_amount, 2) }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right">₱{{ number_format($line->commission, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($serviceCount > $lines->count())
                    <flux:text class="mt-2 text-sm">Showing the first {{ $lines->count() }} of {{ $serviceCount }} services. The commission above includes all of them.</flux:text>
                @endif
            @endif
        </div>
    </div>
</x-spa.layout>