@props(['title', 'description' => null])

<section class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="lg">{{ $title }}</flux:heading>

            @if ($description)
                <flux:text class="mt-1 text-sm">{{ $description }}</flux:text>
            @endif
        </div>

        @isset($action)
            <div>{{ $action }}</div>
        @endisset
    </div>

    <div>{{ $slot }}</div>
</section>