<form wire:submit="save" class="max-w-3xl space-y-6">
    <div class="grid gap-4 md:grid-cols-2">
        <div>
            <flux:input label="Service ID" :value="$service->service_id" disabled />
            <flux:text class="mt-1 text-xs">The Service ID cannot be changed.</flux:text>
        </div>

        <div></div>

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
        Price changes apply to future transactions only. Leave the duration empty for services without a fixed time.
    </flux:text>

    <div class="flex gap-2">
        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
            Save changes
        </flux:button>
        <flux:button :href="route('services.show', $service)">Cancel</flux:button>
    </div>
</form>