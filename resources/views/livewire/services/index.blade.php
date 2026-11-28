<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            @if ($this->filtersActive)
                Showing {{ $this->services->total() }} of {{ $this->totalServices }}
                {{ Str::plural('service', $this->totalServices) }}
            @else
                {{ $this->totalServices }} {{ Str::plural('service', $this->totalServices) }} registered
            @endif
        </flux:text>

        @can('admin')
            @if (Route::has('services.create'))
                <flux:button variant="primary" icon="plus" :href="route('services.create')">Add service</flux:button>
            @endif
        @endcan
    </div>

    @if ($this->totalServices > 0)
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-80">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    placeholder="Search by service name or ID"
                    aria-label="Search services"
                />
            </div>

            <div class="w-full sm:w-60">
                <flux:select wire:model.live="categoryFilter" aria-label="Filter by category">
                    <flux:select.option value="">All categories</flux:select.option>
                    @foreach ($this->categories as $category)
                        <flux:select.option :value="$category->id">{{ $category->category_name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->filtersActive)
                <flux:button icon="x-mark" wire:click="resetFilters">Reset</flux:button>
            @endif
        </div>
    @endif

    @if ($this->services->isEmpty())
        @if ($this->filtersActive)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="magnifying-glass" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No matching services</flux:heading>
                <flux:text class="mt-1">Try a different name, Service ID or category.</flux:text>
                <flux:button class="mt-4" icon="x-mark" wire:click="resetFilters">Reset search and filter</flux:button>
            </div>
        @else
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="sparkles" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No services yet</flux:heading>
                <flux:text class="mt-1">
                    @if ($this->hasCategories)
                        Services you add will appear here.
                    @else
                        Create a service category first, then add your services.
                    @endif
                </flux:text>

                @can('admin')
                    @if (! $this->hasCategories)
                        <flux:button class="mt-4" icon="tag" :href="route('service-categories.index')">Go to Service Categories</flux:button>
                    @elseif (Route::has('services.create'))
                        <flux:button variant="primary" icon="plus" class="mt-4" :href="route('services.create')">Add the first service</flux:button>
                    @endif
                @endcan
            </div>
        @endif
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Service ID</th>
                        <th class="px-4 py-3 font-medium">Service Name</th>
                        <th class="px-4 py-3 font-medium">Category</th>
                        <th class="px-4 py-3 font-medium">Duration</th>
                        <th class="px-4 py-3 text-right font-medium">Price</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->services as $service)
                        <tr wire:key="service-{{ $service->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 font-medium">{{ $service->service_id }}</td>
                            <td class="px-4 py-3">{{ $service->service_name }}</td>
                            <td class="px-4 py-3">{{ $service->category->category_name }}</td>
                            <td class="px-4 py-3">{{ $service->duration ? $service->duration.' minutes' : '—' }}</td>
                            <td class="px-4 py-3 text-right">₱{{ number_format($service->price, 2) }}</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-2">
                                    <flux:button size="sm" icon="eye" :href="route('services.show', $service)">View</flux:button>

                                    @can('admin')
                                        <flux:button size="sm" icon="pencil-square" :href="route('services.edit', $service)">Edit</flux:button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <flux:pagination :paginator="$this->services" />
    @endif
</div>