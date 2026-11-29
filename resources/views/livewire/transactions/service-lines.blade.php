@php
    $isOpen = $transaction->isOpen();
    $statusColors = ['pending' => 'zinc', 'in_progress' => 'blue', 'completed' => 'green', 'cancelled' => 'red'];
@endphp

<div class="space-y-4 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg">Services</flux:heading>
        <flux:text class="text-sm">
            {{ $this->details->count() }} of {{ \App\Livewire\Transactions\ServiceLines::MAX_LINES }} service entries
            · {{ $transaction->number_of_customers }} {{ Str::plural('customer', $transaction->number_of_customers) }}
        </flux:text>
    </div>

    @if ($notice)
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @if ($error)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$error" />
    @endif

    @if ($isOpen)
        @if ($this->services->isEmpty())
            <flux:callout variant="warning" icon="exclamation-triangle" heading="No services are available to add.">
                <x-slot name="text">
                    Services are managed under Records → Services. An Administrator needs to add them first.
                </x-slot>
            </flux:callout>
        @else
            <form wire:submit="addService" class="grid items-end gap-3 sm:grid-cols-[1fr_7rem_auto]">
                <flux:select wire:model="service_id" label="Service">
                    <flux:select.option value="">Select a service…</flux:select.option>
                    @foreach ($this->services as $service)
                        <flux:select.option :value="$service->id">
                            {{ $service->service_name }} ({{ $service->service_id }})
                            · {{ $service->category->category_name }}
                            · {{ $service->duration ? $service->duration.' min' : 'no fixed time' }}
                            · ₱{{ number_format($service->price, 2) }}
                        </flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="quantity" type="number" min="1" max="{{ \App\Livewire\Transactions\ServiceLines::MAX_QUANTITY }}"
                    step="1" inputmode="numeric" label="Quantity" />

                <flux:button type="submit" variant="primary" icon="plus" wire:loading.attr="disabled" wire:target="addService">
                    Add
                </flux:button>
            </form>
        @endif
    @else
        <flux:callout variant="warning" icon="lock-closed"
            heading="This transaction is paid, so its services can no longer be changed." />
    @endif

    @if ($this->details->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600">
            <flux:text>
                No services have been added yet.
                @if ($isOpen) Choose a service above to start. @endif
            </flux:text>
        </div>

        @if (auth()->user()->isAdmin() || $transaction->created_by === auth()->id())
            <div>
                <livewire:transactions.discard :transaction="$transaction" :key="'discard-'.$transaction->id" />
            </div>
        @endif
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">#</th>
                        <th class="px-4 py-3 font-medium">Service</th>
                        <th class="px-4 py-3 font-medium">Category</th>
                        <th class="px-4 py-3 font-medium">Duration</th>
                        <th class="px-4 py-3 text-right font-medium">Price</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->details as $detail)
                        <tr wire:key="detail-{{ $detail->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 text-zinc-500">{{ $loop->iteration }}</td>
                            <td class="px-4 py-3">
                                {{ $detail->service->service_name }}
                                <span class="text-zinc-500">({{ $detail->service->service_id }})</span>
                            </td>
                            <td class="px-4 py-3">{{ $detail->service->category->category_name }}</td>
                            <td class="px-4 py-3">{{ $detail->duration ? $detail->duration.' minutes' : '—' }}</td>
                            <td class="px-4 py-3 text-right">₱{{ number_format($detail->service_price, 2) }}</td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$statusColors[$detail->service_status->value]">
                                    {{ $detail->service_status->label() }}
                                </flux:badge>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end">
                                    @if ($isOpen && $detail->service_status === \App\Enums\ServiceStatus::Pending)
                                        <flux:button size="sm" variant="danger" icon="trash"
                                            wire:click="removeLine({{ $detail->id }})"
                                            wire:confirm="Remove {{ $detail->service->service_name }} from this transaction?">
                                            Remove
                                        </flux:button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
                        <td colspan="4" class="px-4 py-3 text-right font-medium">Subtotal (before discounts)</td>
                        <td class="px-4 py-3 text-right font-medium">
                            ₱{{ number_format($this->details->sum(fn ($detail) => (float) $detail->service_price), 2) }}
                        </td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>