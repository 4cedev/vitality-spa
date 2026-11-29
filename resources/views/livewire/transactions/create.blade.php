<form wire:submit="save" class="max-w-3xl space-y-6">
    <div class="grid gap-4 md:grid-cols-2">
        <flux:select wire:model.live="transaction_type" label="Transaction type" required>
            @foreach (\App\Enums\TransactionType::cases() as $type)
                <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:input label="Transaction date/time" value="Recorded automatically when you save" disabled />

        @if ($transaction_type === 'appointment')
            <div class="md:col-span-2 md:max-w-sm">
                <flux:input wire:model="scheduled_at" type="datetime-local" label="Scheduled date/time" required />
            </div>
        @endif

        <div class="md:col-span-2">
            <flux:input wire:model="primary_customer_name" label="Primary customer name" placeholder="Name the transaction is registered under" required />
        </div>

        <flux:input wire:model="number_of_customers" type="number" min="1" max="50" step="1" inputmode="numeric"
            label="Number of customers" required />

        <flux:select wire:model="service_location" label="Service location" required>
            @foreach (\App\Enums\ServiceLocation::cases() as $location)
                <flux:select.option :value="$location->value">{{ $location->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:text class="text-sm">
        The Transaction ID is assigned when you save. You'll add the services each customer receives on the next screen.
    </flux:text>

    <div class="flex gap-2">
        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
            Create transaction
        </flux:button>
        <flux:button :href="route('transactions.index')">Cancel</flux:button>
    </div>
</form>