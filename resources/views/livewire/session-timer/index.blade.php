@php $nowMs = $now->getTimestamp() * 1000; @endphp

<div wire:poll.30s class="space-y-8">
    @if ($notice)
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @if ($error)
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$error" />
    @endif

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-2">
            <flux:badge color="zinc">{{ $pendingTotal }} pending</flux:badge>
            <flux:badge color="blue">{{ $active->count() }} in progress</flux:badge>
            @if ($timeUpCount > 0)
                <flux:badge color="red">{{ $timeUpCount }} past expected time</flux:badge>
            @endif
        </div>

        <flux:text class="text-sm">The list refreshes every 30 seconds. Countdowns tick every second.</flux:text>
    </div>

    {{-- A. Pending services --}}
    <section class="space-y-3">
        <flux:heading size="lg">Pending services</flux:heading>
        <flux:text class="text-sm">
            A service needs an assigned employee before it can start. Assign one on the transaction page.
        </flux:text>

        @if ($pending->isEmpty())
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600">
                <flux:text>No pending services. Services waiting to start will appear here.</flux:text>
            </div>
        @else
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Transaction</th>
                            <th class="px-4 py-3 font-medium">Customer</th>
                            <th class="px-4 py-3 font-medium">Service</th>
                            <th class="px-4 py-3 font-medium">Employee</th>
                            <th class="px-4 py-3 font-medium">Duration</th>
                            <th class="px-4 py-3 font-medium">Location</th>
                            <th class="px-4 py-3 text-right font-medium">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pending as $detail)
                            <tr wire:key="pending-{{ $detail->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                <td class="px-4 py-3">
                                    <a href="{{ route('transactions.show', $detail->transaction) }}" class="font-medium underline">
                                        {{ $detail->transaction->transaction_id }}
                                    </a>
                                </td>
                                <td class="px-4 py-3">
                                    {{ $detail->transaction->primary_customer_name }}
                                    @if ($detail->transaction->scheduled_at)
                                        <div class="text-xs text-zinc-500">
                                            Appointment · {{ $detail->transaction->scheduled_at->format('M j, g:i A') }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    {{ $detail->service->service_name }}
                                    <span class="text-zinc-500">({{ $detail->service->service_id }})</span>
                                </td>
                                <td class="px-4 py-3">
                                    @if ($detail->employee)
                                        {{ $detail->employee->full_name }}
                                        <span class="text-zinc-500">({{ $detail->employee->employee_id }})</span>
                                    @else
                                        <span class="text-amber-600 dark:text-amber-400">Unassigned</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">{{ $detail->duration ? $detail->duration.' minutes' : 'No fixed duration' }}</td>
                                <td class="px-4 py-3">{{ $detail->transaction->service_location->label() }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-2">
                                        @unless ($detail->assigned_employee_id)
                                            <a href="{{ route('transactions.show', $detail->transaction) }}"
                                               class="self-center text-xs text-amber-600 underline dark:text-amber-400">
                                                Assign an employee first
                                            </a>
                                        @endunless

                                        <flux:button size="sm" variant="primary" icon="play"
                                            wire:click="startService({{ $detail->id }})"
                                            wire:loading.attr="disabled" wire:target="startService"
                                            :disabled="! $detail->assigned_employee_id">
                                            Start Service
                                        </flux:button>
                                        <flux:button size="sm" icon="eye" :href="route('transactions.show', $detail->transaction)">Open</flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($pendingTotal > $pending->count())
                <flux:text class="text-sm">
                    Showing the first {{ $pending->count() }} of {{ $pendingTotal }} pending services.
                </flux:text>
            @endif
        @endif
    </section>

    {{-- B. Active services --}}
    <section class="space-y-3">
        <flux:heading size="lg">Active services</flux:heading>
        <flux:text class="text-sm">
            A session stays In Progress when its time is up, until you complete it.
        </flux:text>

        @if ($active->isEmpty())
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600">
                <flux:text>No active services. Sessions in progress will appear here with their remaining time.</flux:text>
            </div>
        @else
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Transaction</th>
                            <th class="px-4 py-3 font-medium">Customer</th>
                            <th class="px-4 py-3 font-medium">Service</th>
                            <th class="px-4 py-3 font-medium">Employee</th>
                            <th class="px-4 py-3 font-medium">Expected duration</th>
                            <th class="px-4 py-3 font-medium">Remaining time</th>
                            <th class="px-4 py-3 text-right font-medium">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($active as $detail)
                            @php
                                $left = \App\Support\SessionClock::describe($detail, $now);
                                $endsAt = $detail->expectedEndAt();
                            @endphp

                            <tr wire:key="active-{{ $detail->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                <td class="px-4 py-3">
                                    <a href="{{ route('transactions.show', $detail->transaction) }}" class="font-medium underline">
                                        {{ $detail->transaction->transaction_id }}
                                    </a>
                                </td>
                                <td class="px-4 py-3">{{ $detail->transaction->primary_customer_name }}</td>
                                <td class="px-4 py-3">
                                    {{ $detail->service->service_name }}
                                    <span class="text-zinc-500">({{ $detail->service->service_id }})</span>
                                </td>
                                <td class="px-4 py-3">
                                    @if ($detail->employee)
                                        {{ $detail->employee->full_name }}
                                        <span class="text-zinc-500">({{ $detail->employee->employee_id }})</span>
                                    @else
                                        <span class="text-zinc-400">Unassigned</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    @if ($detail->duration)
                                        {{ $detail->duration }} minutes
                                    @else
                                        No fixed duration
                                    @endif

                                    @if ($detail->started_at)
                                        <div class="text-xs text-zinc-500">Started {{ $detail->started_at->format('g:i A') }}</div>
                                    @endif
                                    @if ($endsAt)
                                        <div class="text-xs text-zinc-500">Ends about {{ $endsAt->format('g:i A') }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <x-session-countdown
                                        :end="$endsAt ? $endsAt->getTimestamp() * 1000 : null"
                                        :start="$detail->started_at ? $detail->started_at->getTimestamp() * 1000 : null"
                                        :now="$nowMs"
                                        :text="$left['text']"
                                        :up="$left['tone'] === 'late'"
                                    />
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-2">
                                        <flux:button size="sm" variant="primary" icon="check"
                                            wire:click="completeService({{ $detail->id }})"
                                            wire:confirm="Mark {{ $detail->service->service_name }} for {{ $detail->transaction->primary_customer_name }} as completed? The end time will be recorded now. This cannot be undone."
                                            wire:loading.attr="disabled" wire:target="completeService">
                                            Complete Service
                                        </flux:button>
                                        <flux:button size="sm" icon="eye" :href="route('transactions.show', $detail->transaction)">Open</flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>