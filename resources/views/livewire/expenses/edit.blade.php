@php
    $expense = $this->expense;
    $wasPaid = $this->wasPaid;
@endphp

<div class="max-w-3xl space-y-8">
    @if ($expense)
    @if ($formError)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$formError" />
    @endif

    <form wire:submit="save" class="space-y-6">
        {{-- Fixed by the system: shown, never editable --}}
        <div class="grid gap-4 md:grid-cols-3">
            <flux:input label="Expense ID" :value="$expense->expense_id" disabled />
            <flux:input label="Recorded by" :value="$expense->recorder->name" disabled />
            <flux:input label="Date created" :value="$expense->created_at->format('M j, Y, g:i A')" disabled />
        </div>

        <flux:text class="text-sm">The Expense ID, who recorded the expense and when it was created cannot be changed.</flux:text>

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
                <flux:input wire:model="description" label="Description" maxlength="255" required />
            </div>

            <flux:input wire:model="amount" inputmode="decimal" label="Amount (₱)" required />

            @if ($wasPaid)
                <flux:input label="Payment status" value="Paid" disabled />

                <div>
                    <flux:input wire:model="payment_date" type="date" label="Payment date"
                        max="{{ now()->format('Y-m-d') }}" required />
                    <flux:text class="mt-1 text-xs">A paid expense stays paid. You can still correct its date, amount and details.</flux:text>
                </div>
            @else
                <flux:select wire:model.live="payment_status" label="Payment status" required>
                    @foreach (\App\Enums\PaymentStatus::cases() as $status)
                        <flux:select.option :value="$status->value">{{ $status->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($payment_status === 'paid')
                    <div>
                        <flux:input wire:model="payment_date" type="date" label="Payment date"
                            max="{{ now()->format('Y-m-d') }}" required />
                        <flux:text class="mt-1 text-xs">Once saved as paid, an expense cannot be set back to unpaid.</flux:text>
                    </div>
                @endif
            @endif
        </div>

        <div class="flex gap-2">
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                Save changes
            </flux:button>
            <flux:button :href="route('expenses.show', $expense)">Cancel</flux:button>
        </div>
    </form>

    <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
        <flux:heading size="lg" class="mb-2">Delete expense</flux:heading>

        @if ($wasPaid)
            <flux:text class="text-sm">
                A paid expense is a permanent record of money that left the business, so it cannot be deleted.
                If something is wrong, correct it above.
            </flux:text>
        @else
            <flux:text class="mb-4 text-sm">
                Use this for an unpaid expense that was entered by mistake. It disappears from the Expenses list,
                and the system keeps a record of who deleted it.
            </flux:text>

            <flux:button variant="danger" icon="trash" wire:click="delete"
                wire:confirm="Delete {{ $expense->expense_id }} ({{ $expense->description }}, ₱{{ number_format($expense->amount, 2) }})? It will be removed from the Expenses list and cannot be restored from the app."
                wire:loading.attr="disabled" wire:target="delete">
                Delete expense
            </flux:button>
        @endif
    </div>
    @endif
</div>