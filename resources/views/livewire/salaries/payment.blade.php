<div id="payment" class="space-y-4 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
    @php $record = $this->salary; @endphp

    @if ($record)
        <flux:heading size="lg">Payment</flux:heading>

        @if ($formError)
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$formError" />
        @endif

        <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
            <div>
                <dt class="text-zinc-500">{{ $record->isPaid() ? 'Amount paid' : 'Amount to pay' }}</dt>
                <dd class="mt-1 text-xl font-semibold">₱{{ number_format($record->net_salary, 2) }}</dd>
            </div>
            <div>
                <dt class="text-zinc-500">Payment status</dt>
                <dd class="mt-1">
                    <flux:badge :color="$record->isPaid() ? 'green' : 'amber'">{{ $record->payment_status->label() }}</flux:badge>
                </dd>
            </div>
        </dl>

        @if ($record->isPaid())
            <flux:callout variant="success" icon="check-circle" heading="Salary paid.">
                <x-slot name="text">
                    {{ $record->payment_date?->format('F j, Y') }}@if ($record->payer) · recorded by {{ $record->payer->name }}@endif
                </x-slot>
            </flux:callout>
        @elseif ($this->blocker)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="$this->blocker" />
        @else
            <form wire:submit="markPaid" class="space-y-4"
                wire:confirm="Record payment of ₱{{ number_format($record->net_salary, 2) }} to {{ $record->employee->full_name }} for {{ $record->periodLabel() }}? This cannot be undone.">
                <div class="max-w-xs">
                    <flux:input wire:model="payment_date" type="date" label="Payment date"
                        max="{{ now()->format('Y-m-d') }}" required />
                    <flux:text class="mt-1 text-xs">The day the salary was handed to the employee.</flux:text>
                </div>

                <flux:text class="text-sm">
                    Once recorded, this salary record is locked and can no longer be edited or deleted.
                </flux:text>

                <flux:button type="submit" variant="primary" icon="banknotes" wire:loading.attr="disabled" wire:target="markPaid">
                    Record payment of ₱{{ number_format($record->net_salary, 2) }}
                </flux:button>
            </form>
        @endif
    @endif
</div>