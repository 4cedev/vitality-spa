<div class="max-w-3xl">
    @if ($this->categories->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600">
            <flux:icon name="tag" class="mx-auto mb-3 size-10 text-zinc-400" />
            <flux:heading size="lg">You need a category first</flux:heading>
            <flux:text class="mt-1">Every service belongs to a category. Create at least one before adding a service.</flux:text>
            <flux:button variant="primary" icon="tag" class="mt-4" :href="route('service-categories.index')">
                Go to Service Categories
            </flux:button>
        </div>
    @else
        <form wire:submit="save" class="space-y-6">
            <div class="grid gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <flux:input wire:model="service_name" label="Service name" placeholder="e.g. Swedish Massage" required />
                </div>

                <flux:select wire:model="service_category_id" label="Service category" required>
                    <flux:select.option value="">Select a category…</flux:select.option>
                    @foreach ($this->categories as $category)
                        <flux:select.option :value="$category->id">{{ $category->category_name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="duration" type="number" min="1" max="1440" step="1" inputmode="numeric"
                    label="Duration (minutes)" placeholder="e.g. 60" />

                <flux:input wire:model="price" inputmode="decimal" label="Price (₱)" placeholder="e.g. 850" required />
            </div>

            <flux:text class="text-sm">
                The Service ID is assigned automatically. Leave the duration empty for services without a fixed time.
                For different durations or prices of the same service, add a separate record for each.
            </flux:text>

            <div class="flex gap-2">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                    Save service
                </flux:button>
                <flux:button :href="route('services.index')">Cancel</flux:button>
            </div>
        </form>
    @endif
</div>