<x-spa.layout :title="'Edit '.$service->service_name" :subtitle="$service->service_id">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('services.show', $service)">Back to service details</flux:button>

        <livewire:services.edit :service="$service" />
    </div>
</x-spa.layout>