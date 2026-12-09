@php
    $preview = $this->preview;
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);
@endphp

<div class="max-w-4xl space-y-8">
    @if ($formError)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$formError" />
    @endif

    <form wire:submit="save" class="space-y-6">
        <div class="grid gap-4 md:grid-cols-2">
            <div class="md:col-span-2">
                <flux:select wire:model.live="employee_id" label="Employee" required>
                    <flux:select.option value="">Select an employee…</flux:select.option>
                    @foreach ($this->employees as $employee)
                        <flux:select.option :value="$employee->id">
                            {{ $employee->full_name }} ({{ $employee->employee_id }}) · {{ $employee->job_title }}{{ $employee->is_active ? '' : ' · inactive' }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <flux:input wire:model.live="pay_period_start" type="date" label="Pay period start" required />
            <flux:input wire:model.live="pay_period_end" type="date" label="Pay period end" required />

            <div class="flex flex-wrap items-center gap-2 md:col-span-2">
                <flux:button size="sm" type="button" wire:click="setPeriod('first_half')">1st–15th</flux:button>
                <flux:button size="sm" type="button" wire:click="setPeriod('second_half')">16th–end of month</flux:button>
                <flux:button size="sm" type="button" wire:click="setPeriod('whole_month')">Whole month</flux:button>
                <flux:button size="sm" type="button" wire:click="setPeriod('last_month')">Last month</flux:button>
                <flux:text class="text-xs">The period must have ended. Commission counts the transactions paid within it, both days included.</flux:text>
            </div>

            <div>
                <flux:input wire:model.live.debounce.400ms="basic_salary" inputmode="decimal" label="Basic salary (₱)" placeholder="e.g. 5000" required />
                <flux:text class="mt-1 text-xs">Prefilled from the employee's previous record. Use 0 for commission only.</flux:text>
            </div>

            <flux:input wire:model.live.debounce.400ms="deductions" inputmode="decimal" label="Deductions (₱)" placeholder="e.g. 200" />

            <flux:input wire:model.live.debounce.400ms="daily_allowance" inputmode="decimal" label="Daily allowance rate (₱)" placeholder="e.g. 150" />
            <flux:input wire:model.live.debounce.400ms="allowance_days" type="number" min="0" step="1" inputmode="numeric" label="Allowance days" placeholder="Days worked" />

            <div class="md:col-span-2">
                <flux:textarea wire:model="notes" label="Notes (optional)" rows="2" maxlength="{{ \App\Livewire\Salaries\Create::MAX_USER_NOTES }}"
                    placeholder="e.g. Late twice, advance deducted" />
                <flux:text class="mt-1 text-xs">The allowance rate and days are added to the notes automatically.</flux:text>
            </div>
        </div>

        {{-- The review before saving --}}
        <div class="space-y-4 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg">Salary breakdown</flux:heading>

            @if ($preview === null)
                <flux:text>Choose an employee and the pay period, and enter the basic salary, to see the breakdown.</flux:text>
            @elseif (isset($preview['error']))
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="$preview['error']" />
            @else
                @php $calc = $preview['calc']; @endphp

                @if ($preview['notEnded'])
                    <flux:callout variant="warning" icon="clock"
                        heading="This pay period has not ended yet, so it cannot be saved. Commission for unfinished days is incomplete." />
                @endif

                @if (! $calc->isConsistent())
                    <flux:callout variant="danger" icon="exclamation-triangle"
                        heading="Some service commissions do not match the 30% rule, so this salary cannot be saved until they are corrected." />
                @endif

                <dl class="max-w-md space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Basic salary</dt>
                        <dd>{{ $peso($calc->basicCents) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Commission ({{ $calc->serviceCount }} {{ Str::plural('service', $calc->serviceCount) }}, 30% of net)</dt>
                        <dd>{{ $peso($calc->commissionCents) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">
                            Allowance
                            @if ($calc->allowanceCents > 0)
                                ({{ $peso($calc->dailyAllowanceCents) }} × {{ $calc->allowanceDays }} {{ Str::plural('day', $calc->allowanceDays) }})
                            @endif
                        </dt>
                        <dd>{{ $peso($calc->allowanceCents) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-zinc-500">Deductions</dt>
                        <dd>− {{ $peso($calc->deductionsCents) }}</dd>
                    </div>
                    <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-zinc-700">
                        <dt>Net salary</dt>
                        <dd>{{ $peso($calc->netCents) }}</dd>
                    </div>
                </dl>

                @if ($preview['awaitingPayment'] > 0)
                    @php
                        $waiting = $preview['awaitingPayment'];
                        $waitingText = $waiting.' completed '.Str::plural('service', $waiting).' for this employee '
                            .($waiting === 1 ? 'is' : 'are').' waiting for payment. '
                            .($waiting === 1 ? 'It is counted in the period when its transaction is paid.' : 'They are counted in the period when their transaction is paid.');
                    @endphp
                    <flux:text class="text-sm">{{ $waitingText }}</flux:text>
                @endif

                <div>
                    <flux:heading size="sm" class="mb-2">Services included in the commission</flux:heading>

                    @if ($preview['lines']->isEmpty())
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
                                    @foreach ($preview['lines'] as $line)
                                        <tr wire:key="line-{{ $line->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                            <td class="px-4 py-2">
                                                <a href="{{ route('transactions.show', $line->transaction) }}" class="underline">{{ $line->transaction->transaction_id }}</a>
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-2">{{ $line->transaction->paid_at->format('M j, Y, g:i A') }}</td>
                                            <td class="px-4 py-2">{{ $line->service->service_name }}</td>
                                            <td class="px-4 py-2 text-right">₱{{ number_format($line->net_amount, 2) }}</td>
                                            <td class="px-4 py-2 text-right">₱{{ number_format($line->commission, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @if ($calc->serviceCount > $preview['lines']->count())
                            <flux:text class="mt-2 text-sm">
                                Showing the first {{ $preview['lines']->count() }} of {{ $calc->serviceCount }} services. The total includes all of them.
                            </flux:text>
                        @endif
                    @endif
                </div>
            @endif
        </div>

        <flux:text class="text-sm">
            The amounts above are a preview. When you save, the server recalculates everything from the saved transactions.
            The Salary ID is assigned when you save, and the record starts as Unpaid.
        </flux:text>

        <div class="flex gap-2">
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                Save salary record
            </flux:button>
            <flux:button :href="route('salaries.index')">Cancel</flux:button>
        </div>
    </form>
</div>