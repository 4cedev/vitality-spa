@php
    $record = $this->salary;
    $preview = $this->preview;
    $peso = fn (int $cents) => '₱'.number_format($cents / 100, 2);
@endphp

<div class="max-w-3xl space-y-8">
    @if ($record)
        @if ($formError)
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$formError" />
        @endif

        @if ($record->isPaid())
            <flux:callout variant="warning" icon="lock-closed"
                heading="This salary record has been paid, so it can no longer be changed." />

            <div>
                <flux:button :href="route('salaries.show', $record)">Back to salary record</flux:button>
            </div>
        @else
            <form wire:submit="save" class="space-y-6">
                {{-- Fixed by the system: shown, never editable --}}
                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input label="Salary ID" :value="$record->salary_id" disabled />
                    <flux:input label="Employee" :value="$record->employee->full_name.' ('.$record->employee->employee_id.')'" disabled />
                    <flux:input label="Pay period" :value="$record->periodLabel()" disabled />
                    <flux:input label="Prepared by" :value="$record->preparer->name" disabled />
                </div>

                <flux:text class="text-sm">
                    The employee and pay period cannot be changed, because the commission depends on them.
                    To fix a wrong period, delete this unpaid record below and prepare it again.
                </flux:text>

                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input wire:model.live.debounce.400ms="basic_salary" inputmode="decimal" label="Basic salary (₱)" required />
                    <flux:input wire:model.live.debounce.400ms="deductions" inputmode="decimal" label="Deductions (₱)" />

                    <flux:input wire:model.live.debounce.400ms="daily_allowance" inputmode="decimal" label="Daily allowance rate (₱)" placeholder="e.g. 150" />
                    <flux:input wire:model.live.debounce.400ms="allowance_days" type="number" min="0" step="1" inputmode="numeric" label="Allowance days" placeholder="Days worked" />

                    @if ($allowanceGuessed)
                        <div class="md:col-span-2">
                            <flux:text class="text-xs">
                                The allowance on this record was not entered as a daily rate, so it is shown as one day at the full amount.
                                Saving will describe it that way in the notes.
                            </flux:text>
                        </div>
                    @endif

                    <div class="md:col-span-2">
                        <flux:textarea wire:model="notes" label="Notes (optional)" rows="2" maxlength="{{ \App\Livewire\Salaries\Edit::MAX_USER_NOTES }}" />
                        <flux:text class="mt-1 text-xs">The allowance rate and days are added to the notes automatically.</flux:text>
                    </div>
                </div>

                <div class="space-y-3 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
                    <flux:heading size="lg">Updated breakdown</flux:heading>

                    @if ($preview === null)
                        <flux:text>Enter the basic salary to see the breakdown.</flux:text>
                    @elseif (isset($preview['error']))
                        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$preview['error']" />
                    @else
                        @php $calc = $preview['calc']; @endphp

                        @if (! $calc->isConsistent())
                            <flux:callout variant="danger" icon="exclamation-triangle"
                                heading="Some service commissions do not match the 30% rule, so this record cannot be saved until they are corrected." />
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
                                <dt class="text-zinc-500">Allowance</dt>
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

                        @if ($calc->commissionCents !== \App\Support\Money::cents($record->total_commission))
                            <flux:text class="text-sm">
                                The saved commission is {{ $peso(\App\Support\Money::cents($record->total_commission)) }}. It will be updated to the figure above when you save.
                            </flux:text>
                        @endif
                    @endif
                </div>

                <flux:text class="text-sm">The amounts above are a preview. When you save, the server recalculates everything from the saved transactions.</flux:text>

                <div class="flex gap-2">
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                        Save changes
                    </flux:button>
                    <flux:button :href="route('salaries.show', $record)">Cancel</flux:button>
                </div>
            </form>

            <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
                <flux:heading size="lg" class="mb-2">Delete salary record</flux:heading>

                <flux:text class="mb-4 text-sm">
                    Use this for an unpaid record that was prepared by mistake, for example for the wrong pay period.
                    It disappears from the Salary list, the system keeps a record of who deleted it, and the employee's period can be prepared again.
                </flux:text>

                <flux:button variant="danger" icon="trash" wire:click="delete"
                    wire:confirm="Delete {{ $record->salary_id }} for {{ $record->employee->full_name }} ({{ $record->periodLabel() }})? It will be removed from the Salary list and cannot be restored from the app."
                    wire:loading.attr="disabled" wire:target="delete">
                    Delete salary record
                </flux:button>
            </div>
        @endif
    @endif
</div>