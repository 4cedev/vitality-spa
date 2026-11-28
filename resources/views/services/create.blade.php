<x-spa.layout title="Add Service" subtitle="Register a new spa service">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('services.index')">Back to Services</flux:button>

        <livewire:services.create />
    </div>
</x-spa.layout>