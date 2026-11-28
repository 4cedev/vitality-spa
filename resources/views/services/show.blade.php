<x-spa.layout :title="$service->service_name" :subtitle="$service->service_id">
    <div class="max-w-3xl space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:button icon="arrow-left" :href="route('services.index')">Back to Services</flux:button>

            @can('admin')
                <flux:button variant="primary" icon="pencil-square" :href="route('services.edit', $service)">Edit</flux:button>
            @endcan
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">Service information</flux:heading>

            <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-zinc-500">Service ID</dt>
                    <dd class="mt-1 font-medium">{{ $service->service_id }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Service name</dt>
                    <dd class="mt-1 font-medium">{{ $service->service_name }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Category</dt>
                    <dd class="mt-1">
                        {{ $service->category->category_name }}
                        <span class="text-zinc-500">({{ $service->category->category_id }})</span>
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Duration</dt>
                    <dd class="mt-1">
                        @if ($service->duration)
                            {{ $service->duration }} minutes
                        @else
                            <span class="text-zinc-400">No fixed duration</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Regular price</dt>
                    <dd class="mt-1 font-medium">₱{{ number_format($service->price, 2) }}</dd>
                </div>
                <div></div>
                <div>
                    <dt class="text-zinc-500">Record added</dt>
                    <dd class="mt-1">{{ $service->created_at->format('F j, Y, g:i A') }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">Last updated</dt>
                    <dd class="mt-1">{{ $service->updated_at->format('F j, Y, g:i A') }}</dd>
                </div>
            </dl>
        </div>
    </div>
</x-spa.layout>