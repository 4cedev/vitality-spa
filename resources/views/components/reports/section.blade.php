@props(['title', 'description', 'basis'])

<section class="space-y-4">
    <div>
        <flux:heading size="lg">{{ $title }}</flux:heading>
        <flux:text class="mt-1">{{ $description }}</flux:text>
        <flux:text class="mt-1 text-xs text-zinc-500">{{ $basis }}</flux:text>
    </div>

    <div>
        {{ $slot }}
    </div>
</section>