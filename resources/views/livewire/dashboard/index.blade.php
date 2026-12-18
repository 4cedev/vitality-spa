@php
    $user = auth()->user();
    $welcome = 'Welcome back, '.$user->name.' · '.now()->format('l, F j, Y');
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
            @foreach (\App\Livewire\Dashboard\Index::ACTIVITY as $key => $group)
                <div wire:key="activity-{{ $key }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="text-sm text-zinc-500">{{ $group['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold text-zinc-400">—</div>
                    <div class="mt-1 text-xs text-zinc-500">{{ $group['hint'] }}</div>
                </div>
            @endforeach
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