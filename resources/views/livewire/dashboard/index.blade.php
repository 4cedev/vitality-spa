@php
    $user = auth()->user();
    $welcome = 'Welcome back, '.$user->name.' · '.now()->format('l, F j, Y');
    $nowMs = $now->getTimestamp() * 1000;
@endphp

<div wire:poll.60s class="space-y-10">
    <div class="flex flex-wrap items-center gap-3">
        <flux:text>{{ $welcome }}</flux:text>
        <flux:badge size="sm">{{ $user->role->label() }}</flux:badge>
    </div>

    <x-dashboard.section title="Business overview" description="Today's activity at the spa.">
        <div class="grid gap-4 sm:grid-cols-2 {{ $isAdmin ? 'xl:grid-cols-4' : '' }}">
            @foreach ($cards as $key => $card)
                <div wire:key="overview-{{ $key }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">{{ $card['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $card['value'] }}</div>
                    <div class="mt-1 text-xs {{ $card['alert'] ? 'font-semibold text-red-600 dark:text-red-400' : 'text-zinc-500' }}">{{ $card['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <flux:text class="mt-3 text-xs">
            {{ $isAdmin ? 'Figures refresh every minute. Income and expenses are counted by the day they were paid.' : 'Figures refresh every minute.' }}
        </flux:text>
    </x-dashboard.section>

    <x-dashboard.section title="Service activity" description="What is happening with services right now.">
        <x-slot name="action">
            <flux:button size="sm" icon="clock" :href="route('sessions.index')">Open Session Timer</flux:button>
        </x-slot>

        <div class="grid gap-4 md:grid-cols-3">
            @foreach ($activityCards as $key => $card)
                <div wire:key="activity-{{ $key }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">{{ $card['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $card['value'] }}</div>
                    <div class="mt-1 text-xs {{ $card['alert'] ? 'font-semibold text-amber-600 dark:text-amber-400' : 'text-zinc-500' }}">{{ $card['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="mt-6 space-y-3">
            <flux:heading size="sm">Currently ongoing</flux:heading>

            @if ($ongoing->isEmpty())
                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-8 text-center dark:border-zinc-600">
                    <flux:text>No services are in progress right now.</flux:text>
                </div>
            @else
                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">Service</th>
                                <th class="px-4 py-3 font-medium">Employee</th>
                                <th class="px-4 py-3 font-medium">Customer</th>
                                <th class="px-4 py-3 font-medium">Started</th>
                                <th class="px-4 py-3 font-medium">Duration</th>
                                <th class="px-4 py-3 font-medium">Remaining time</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ongoing as $detail)
                                @php
                                    $left = \App\Support\SessionClock::describe($detail, $now);
                                    $endsAt = $detail->expectedEndAt();
                                @endphp

                                <tr wire:key="ongoing-{{ $detail->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                    <td class="px-4 py-3">
                                        {{ $detail->service->service_name }}
                                        <span class="text-zinc-500">({{ $detail->service->service_id }})</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        @if ($detail->employee)
                                            {{ $detail->employee->full_name }}
                                        @else
                                            <span class="text-zinc-400">Unassigned</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $detail->transaction->primary_customer_name }}
                                        <div class="text-xs">
                                            <a href="{{ route('transactions.show', $detail->transaction) }}" class="text-zinc-500 underline">{{ $detail->transaction->transaction_id }}</a>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">{{ $detail->started_at?->format('g:i A') }}</td>
                                    <td class="px-4 py-3">{{ $detail->duration ? $detail->duration.' minutes' : 'No fixed duration' }}</td>
                                    <td class="px-4 py-3">
                                        <x-session-countdown
                                            :end="$endsAt ? $endsAt->getTimestamp() * 1000 : null"
                                            :start="$detail->started_at ? $detail->started_at->getTimestamp() * 1000 : null"
                                            :now="$nowMs"
                                            :text="$left['text']"
                                            :up="$left['tone'] === 'late'"
                                        />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($ongoingMore > 0)
                    <flux:text class="text-sm">
                        Showing the first {{ $ongoing->count() }} of {{ $ongoingTotal }} ongoing services.
                        <a href="{{ route('sessions.index') }}" class="underline">Open the Session Timer</a> to see them all.
                    </flux:text>
                @endif
            @endif
        </div>
    </x-dashboard.section>

    <div class="grid gap-10 xl:grid-cols-3">
        <div class="{{ $isAdmin ? 'xl:col-span-2' : 'xl:col-span-3' }}">
            <x-dashboard.section title="Recent transactions" description="The latest customer visits and group orders.">
                <x-slot name="action">
                    <flux:button size="sm" icon="clipboard-document-list" :href="route('transactions.index')">View all transactions</flux:button>
                </x-slot>

                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600">
                    <flux:text>The latest transactions are listed here in a later step.</flux:text>
                </div>
            </x-dashboard.section>
        </div>

        @if ($isAdmin)
            <div>
                <x-dashboard.section title="Financial overview" description="This month, as money actually received and paid out.">
                    <x-slot name="action">
                        <flux:button size="sm" icon="chart-bar" :href="route('reports.index', ['report' => 'summary'])">Open financial summary</flux:button>
                    </x-slot>

                    <dl class="space-y-3 rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                        @foreach (['Service income', 'Paid expenses', 'Paid salaries', 'Financial balance'] as $label)
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-500">{{ $label }}</dt>
                                <dd class="font-semibold text-zinc-400">—</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-dashboard.section>
            </div>
        @endif
    </div>
</div>