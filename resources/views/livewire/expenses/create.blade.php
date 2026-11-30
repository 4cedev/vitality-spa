<form wire:submit="save" class="max-w-3xl space-y-6">
    @if ($formError)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$formError" />
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        <div>
            <flux:input wire:model="expense_date" type="date" label="Expense date"
                max="{{ now()->format('Y-m-d') }}" required />
            <flux:text class="mt-1 text-xs">The day the money was actually spent.</flux:text>
        </div>

        <flux:select wire:model="category" label="Category" required>
            <flux:select.option value="">Select a category…</flux:select.option>
            @foreach (\App\Enums\ExpenseCategory::cases() as $category)
                <flux:select.option :value="$category->value">{{ $category->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <div class="md:col-span-2">
            <flux:input wire:model="description" label="Description" maxlength="255"
                placeholder="e.g. Monthly laundry service" required />
        </div>

        <flux:input wire:model="amount" inputmode="decimal" label="Amount (₱)" placeholder="e.g. 1200.50" required />

        <flux:select wire:model.live="payment_status" label="Payment status" required>
            @foreach (\App\Enums\PaymentStatus::cases() as $status)
                <flux:select.option :value="$status->value">{{ $status->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($payment_status === 'paid')
            <div>
                <flux:input wire:model="payment_date" type="date" label="Payment date"
                    max="{{ now()->format('Y-m-d') }}" required />
                <flux:text class="mt-1 text-xs">The day the money was handed over.</flux:text>
            </div>
        @endif
    </div>

    <flux:text class="text-sm">
        The Expense ID is assigned when you save, and the expense is recorded under your name.
        Choose Unpaid for a bill that has not been paid yet.
    </flux:text>

    <div class="flex gap-2">
        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
            Save expense
        </flux:button>
        <flux:button :href="route('expenses.index')">Cancel</flux:button>
    </div>
</form>