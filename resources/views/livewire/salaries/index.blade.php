@php
    $current = $this->currentTab;
    $stat = $this->stats[$current];
    $recordsText = $stat['count'].' '.Str::plural('record', $stat['count']);
    $amount = '₱'.number_format($stat['cents'] / 100, 2);

    $summary = match ($current) {
        'unpaid' => "{$amount} still to pay across {$recordsText}",
        'paid' => "{$amount} paid across {$recordsText}",
        default => "{$amount} net salary across {$recordsText}",
    };
@endphp

<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            @if ($this->filtersActive)
                Showing {{ $this->stats['all']['count'] }} of {{ $this->totalRecords }} {{ Str::plural('salary record', $this->totalRecords) }}
            @else
                {{ $this->totalRecords }} {{ Str::plural('salary record', $this->totalRecords) }}
            @endif
        </flux:text>

        <flux:button variant="primary" icon="plus" :href="route('salaries.create')">Prepare salary</flux:button>
    </div>

    @if ($this->totalRecords > 0)
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-80">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    placeholder="Search by employee name, ID or Salary ID"
                    aria-label="Search salary records"
                />
            </div>

            <div class="w-full sm:w-44">
                <flux:input wire:model.live="dateFrom" type="date" label="Pay period from" aria-label="Pay period from" />
            </div>

            <div class="w-full sm:w-44">
                <flux:input wire:model.live="dateTo" type="date" label="Pay period to" aria-label="Pay period to" />
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="sm" wire:click="quickRange('this_month')">This month</flux:button>
            <flux:button size="sm" wire:click="quickRange('last_month')">Last month</flux:button>

            @if ($this->filtersActive)
                <flux:button size="sm" icon="x-mark" wire:click="resetFilters">Reset</flux:button>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['unpaid' => 'Unpaid', 'paid' => 'Paid', 'all' => 'All'] as $key => $label)
                <flux:button size="sm" :variant="$current === $key ? 'primary' : 'filled'"
                    wire:click="$set('tab', '{{ $key }}')">{{ $label }} ({{ $this->stats[$key]['count'] }})</flux:button>
            @endforeach

            <flux:text class="ml-2 text-sm">{{ $summary }}</flux:text>
        </div>
    @endif

    @if ($this->dateRangeInvalid)
        <flux:callout variant="warning" icon="exclamation-triangle"
            heading="The From date is later than the To date, so no salary records can match." />
    @endif

    @if ($this->records->isEmpty())
        @if ($this->totalRecords === 0)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="banknotes" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No salary records yet</flux:heading>
                <flux:text class="mt-1">Prepare a salary once an employee's pay period has ended.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" :href="route('salaries.create')">Prepare salary</flux:button>
            </div>
        @elseif ($this->filtersActive)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="magnifying-glass" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No matching salary records</flux:heading>
                <flux:text class="mt-1">Try a different name, ID or pay period, or check the other tabs.</flux:text>
                <flux:button class="mt-4" icon="x-mark" wire:click="resetFilters">Reset search and dates</flux:button>
            </div>
        @elseif ($current === 'unpaid')
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="check-circle" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No unpaid salary records</flux:heading>
                <flux:text class="mt-1">Every prepared salary has been paid.</flux:text>
            </div>
        @else
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="banknotes" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No paid salary records yet</flux:heading>
                <flux:text class="mt-1">Paid salaries appear here once a payment is recorded.</flux:text>
            </div>
        @endif
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Salary ID</th>
                        <th class="px-4 py-3 font-medium">Employee</th>
                        <th class="px-4 py-3 font-medium">Pay Period</th>
                        <th class="px-4 py-3 text-right font-medium">Basic Salary</th>
                        <th class="px-4 py-3 text-right font-medium">Commission</th>
                        <th class="px-4 py-3 text-right font-medium">Allowance</th>
                        <th class="px-4 py-3 text-right font-medium">Deductions</th>
                        <th class="px-4 py-3 text-right font-medium">Net Salary</th>
                        <th class="px-4 py-3 font-medium">Payment</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->records as $record)
                        <tr wire:key="salary-{{ $record->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 font-medium">{{ $record->salary_id }}</td>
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
                                @if ($record->payment_date)
                                    <div class="mt-1 text-xs text-zinc-500">{{ $record->payment_date->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-2">
                                    <flux:button size="sm" icon="eye" :href="route('salaries.show', $record)">View</flux:button>

                                    @unless ($record->isPaid())
                                        <flux:button size="sm" icon="pencil-square" :href="route('salaries.edit', $record)">Edit</flux:button>
                                        <flux:button size="sm" variant="primary" icon="banknotes" :href="route('salaries.show', $record).'#payment'">Pay</flux:button>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <flux:pagination :paginator="$this->records" />
    @endif
</div>