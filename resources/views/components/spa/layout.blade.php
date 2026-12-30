@props(['title' => null, 'subtitle' => null])

@php
    $user = auth()->user();
    $isAdmin = $user->isAdmin();

    // [label, icon, route name, admin only?]
    $menu = [
        'Operations' => [
            ['Dashboard', 'home', 'dashboard', false],
            ['Transactions', 'document-text', 'transactions.index', false],
            ['Session Timer', 'clock', 'sessions.index', false],
        ],
        'Records' => [
            ['Services', 'sparkles', 'services.index', false],
            ['Service Categories', 'tag', 'service-categories.index', true],
            ['Employees', 'users', 'employees.index', true],
        ],
        'Finance' => [
            ['Expenses', 'credit-card', 'expenses.index', false],
            ['Salary', 'banknotes', 'salaries.index', true],
            ['Reports', 'chart-bar', 'reports.index', true],
        ],
        'Administration' => [
            ['Users', 'user', 'users.index', true],
        ],
    ];

    $initials = Str::of($user->name)->explode(' ')->filter()->map(fn ($part) => Str::substr($part, 0, 1))->take(2)->implode('');
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
</head>
<body class="min-h-screen bg-canvas dark:bg-zinc-900">

    <flux:sidebar sticky collapsible="mobile" class="border-e-0! bg-brand! dark:bg-[#3b0906]!">
        <flux:sidebar.collapse class="absolute end-2 top-2 text-white lg:hidden" />

        <a href="{{ route('dashboard') }}" class="mx-auto mt-2 block" aria-label="Vitality Spa Butuan, go to the Dashboard">
            <img src="{{ asset('images/logo.png') }}" alt="Vitality Spa Butuan" class="h-15 w-15">
        </a>

        <div class="mx-1 mt-3 border-t border-gold/70"></div>

        <nav class="mt-1 flex-1 space-y-3 overflow-y-auto" aria-label="Main menu">
            @foreach ($menu as $group => $items)
                @continue(! $isAdmin && collect($items)->every(fn ($item) => $item[3]))

                <div>
                    <div class="px-2 pb-2 text-sm font-medium text-white/90">{{ $group }}</div>

                    <div class="space-y-1">
                        @foreach ($items as [$label, $icon, $route, $adminOnly])
                            @continue($adminOnly && ! $isAdmin)

                            @php
                                $exists = Route::has($route);
                                $current = $exists && request()->routeIs($route, Str::before($route, '.').'.*');
                            @endphp

                            <a href="{{ $exists ? route($route) : '#' }}"
                                @if ($current) aria-current="page" @endif
                                @class([
                                    'flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-white transition',
                                    'bg-brand-active' => $current,
                                    'hover:bg-white/10' => ! $current,
                                ])>
                                <flux:icon :name="$icon" class="size-4 shrink-0" />
                                <span>{{ $label }}</span>

                                @unless ($exists)
                                    <span class="ml-auto rounded-md bg-white/15 px-1.5 py-0.5 text-xs font-medium">Soon</span>
                                @endunless
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </nav>

        <div class="mt-4 space-y-3 border-t border-gold/70 pt-4">
            @php
                $settingsRoute = collect(['profile.edit', 'settings.profile'])->first(fn ($name) => Route::has($name));
                $card = 'flex items-center gap-3 rounded-lg border border-white/70 px-3 py-2 text-white';
            @endphp

            <{{ $settingsRoute ? 'a href='.route($settingsRoute) : 'div' }} class="{{ $card }} {{ $settingsRoute ? 'transition hover:bg-white/10' : '' }}">
                <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-gold text-xs font-bold text-brand">{{ $initials }}</span>

                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-semibold">{{ $user->name }}</span>
                    <span class="block truncate text-xs text-white/70">{{ $user->role->label() }}</span>
                </span>

                @if ($settingsRoute)
                    <flux:icon name="cog-6-tooth" class="size-5 shrink-0 text-white/80" />
                @endif
            </{{ $settingsRoute ? 'a' : 'div' }}>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="flex w-full items-center gap-3 rounded-lg px-2 py-1 text-sm font-semibold text-white transition hover:bg-white/10">
                    <flux:icon name="arrow-right-start-on-rectangle" class="size-5 shrink-0" />
                    <span>Logout</span>
                </button>
            </form>
        </div>
    </flux:sidebar>

    {{-- Mobile top bar --}}
    <flux:header class="border-b-0! bg-brand! lg:hidden">
        <flux:sidebar.toggle class="text-white lg:hidden" icon="bars-2" inset="left" />
        <flux:spacer />
        <span class="text-sm font-semibold text-white">{{ $title }}</span>
    </flux:header>

    <flux:main>
        <div class="mb-6">
            <h1 class="text-3xl font-bold tracking-tight text-zinc-950 dark:text-white">{{ $title }}</h1>

            @if ($subtitle)
                <p class="mt-1 text-zinc-800 dark:text-zinc-300">{{ $subtitle }}</p>
            @endif
        </div>

        {{ $slot }}
    </flux:main>

    @fluxScripts
</body>
</html>