@php
    $isOpen = $transaction->isOpen();
    $statusColors = ['pending' => 'zinc', 'in_progress' => 'blue', 'completed' => 'green', 'cancelled' => 'red'];
    $assignedCount = $this->details->whereNotNull('assigned_employee_id')->count();
    $counts = $this->details->countBy(fn ($detail) => $detail->service_status->value);
    $hasCancelled = $counts->get('cancelled', 0) > 0;
    $fieldClass = 'h-10 rounded-lg border border-zinc-200 bg-white px-3 text-sm text-zinc-700 dark:border-white/10 dark:bg-zinc-700 dark:text-white';
@endphp

<div class="space-y-4 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg">Services</flux:heading>
        <flux:text class="text-sm">
            {{ $this->details->count() }} of {{ \App\Livewire\Transactions\ServiceLines::MAX_LINES }} service entries
            · {{ $assignedCount }} assigned
            · {{ $transaction->number_of_customers }} {{ Str::plural('customer', $transaction->number_of_customers) }}
        </flux:text>
    </div>

    @if ($this->details->isNotEmpty())
        <div class="flex flex-wrap gap-2">
            @foreach (\App\Enums\ServiceStatus::cases() as $case)
                <flux:badge size="sm" :color="$statusColors[$case->value]">
                    {{ $counts->get($case->value, 0) }} {{ Str::lower($case->label()) }}
                </flux:badge>
            @endforeach
        </div>
    @endif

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

    @if ($isOpen && $this->details->isNotEmpty() && $this->employees->isEmpty())
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No active employees are available to assign.">
            <x-slot name="text">
                Ask the Administrator to add or reactivate employees under Records → Employees.
            </x-slot>
        </flux:callout>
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
                        <th class="px-4 py-3 font-medium">Duration</th>
                        <th class="px-4 py-3 text-right font-medium">Price</th>
                        <th class="px-4 py-3 text-right font-medium">Discount</th>
                        <th class="px-4 py-3 text-right font-medium">Net</th>
                        <th class="px-4 py-3 font-medium">Employee</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->details as $detail)
                        @php
                            $current = $detail->employee;
                            $pending = $isOpen && $detail->service_status === \App\Enums\ServiceStatus::Pending;
                            $inProgress = $isOpen && $detail->service_status === \App\Enums\ServiceStatus::InProgress;
                            $cancelled = $detail->service_status === \App\Enums\ServiceStatus::Cancelled;
                            $discountEditable = $isOpen && ! $cancelled;
                        @endphp

                        <tr wire:key="detail-{{ $detail->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 text-zinc-500">{{ $loop->iteration }}</td>
                            <td class="px-4 py-3">
                                {{ $detail->service->service_name }}
                                <span class="text-zinc-500">({{ $detail->service->service_id }})</span>
                                <div class="text-xs text-zinc-500">{{ $detail->service->category->category_name }}</div>
                            </td>
                            <td class="px-4 py-3">{{ $detail->duration ? $detail->duration.' minutes' : '—' }}</td>
                            <td class="px-4 py-3 text-right">₱{{ number_format($detail->service_price, 2) }}</td>
                            <td class="px-4 py-3 text-right">
                                @if ($discountEditable)
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        value="{{ $detail->discount_amount }}"
                                        wire:key="discount-{{ $detail->id }}-{{ $this->tick }}"
                                        wire:change="setDiscount({{ $detail->id }}, $event.target.value)"
                                        aria-label="Discount for {{ $detail->service->service_name }}"
                                        class="{{ $fieldClass }} w-28 text-right"
                                    >
                                @else
                                    ₱{{ number_format($detail->discount_amount, 2) }}
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right font-medium">
                                @if ($cancelled)
                                    <span class="text-zinc-400">—</span>
                                @else
                                    ₱{{ number_format($detail->net_amount, 2) }}
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                @if ($pending)
                                    <select
                                        wire:key="assign-{{ $detail->id }}-{{ $this->tick }}"
                                        wire:change="assignEmployee({{ $detail->id }}, $event.target.value)"
                                        aria-label="Employee for {{ $detail->service->service_name }}"
                                        class="{{ $fieldClass }} w-full min-w-52"
                                    >
                                        <option value="">Unassigned</option>

                                        @if ($current && ! $current->is_active)
                                            <option value="{{ $current->id }}" selected>
                                                {{ $current->full_name }} ({{ $current->employee_id }}) · inactive
                                            </option>
                                        @endif

                                        @foreach ($this->employees as $employee)
                                            <option value="{{ $employee->id }}" @selected((int) $detail->assigned_employee_id === $employee->id)>
                                                {{ $employee->full_name }} ({{ $employee->employee_id }}) · {{ $employee->job_title }}
                                            </option>
                                        @endforeach
                                    </select>
                                @elseif ($current)
                                    {{ $current->full_name }} <span class="text-zinc-500">({{ $current->employee_id }})</span>
                                @else
                                    <span class="text-zinc-400">Unassigned</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$statusColors[$detail->service_status->value]">
                                    {{ $detail->service_status->label() }}
                                </flux:badge>

                                @if ($detail->started_at)
                                    <div class="mt-1 text-xs text-zinc-500">
                                        @if ($detail->ended_at)
                                            {{ $detail->started_at->format('g:i A') }}
                                            – {{ $detail->ended_at->isSameDay($detail->started_at) ? $detail->ended_at->format('g:i A') : $detail->ended_at->format('M j, g:i A') }}
                                            ({{ abs((int) round($detail->started_at->diffInMinutes($detail->ended_at))) }} min)
                                        @else
                                            Started {{ $detail->started_at->format('g:i A') }}
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @if ($pending)
                                        <flux:button size="sm" variant="primary" icon="play"
                                            wire:click="changeStatus({{ $detail->id }}, 'in_progress')"
                                            :disabled="! $detail->assigned_employee_id"
                                            :title="$detail->assigned_employee_id ? 'Start this service' : 'Assign an employee first'">
                                            Start
                                        </flux:button>
                                    @endif

                                    @if ($inProgress)
                                        <flux:button size="sm" variant="primary" icon="check"
                                            wire:click="changeStatus({{ $detail->id }}, 'completed')"
                                            wire:confirm="Mark {{ $detail->service->service_name }} as completed? This cannot be undone.">
                                            Complete
                                        </flux:button>
                                    @endif

                                    @if ($pending || $inProgress)
                                        <flux:button size="sm" icon="x-circle"
                                            wire:click="changeStatus({{ $detail->id }}, 'cancelled')"
                                            wire:confirm="Cancel {{ $detail->service->service_name }}? It will be left out of the totals and cannot be restarted.">
                                            Cancel service
                                        </flux:button>
                                    @endif

                                    @if ($pending)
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
            </table>
        </div>

        <dl class="ml-auto w-full max-w-sm space-y-2 text-sm">
            <div class="flex justify-between">
                <dt class="text-zinc-500">Total amount (before discounts)</dt>
                <dd>₱{{ number_format($transaction->total_amount, 2) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-zinc-500">Total discount</dt>
                <dd>− ₱{{ number_format($transaction->discount_amount, 2) }}</dd>
            </div>
            <div class="flex justify-between border-t border-zinc-200 pt-2 text-base font-semibold dark:border-zinc-700">
                <dt>Net amount</dt>
                <dd>₱{{ number_format($transaction->net_amount, 2) }}</dd>
            </div>
        </dl>

        @if ($hasCancelled)
            <flux:text class="text-sm">Cancelled services are not included in the totals.</flux:text>
        @endif
    @endif
</div>