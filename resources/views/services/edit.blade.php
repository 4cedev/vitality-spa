<x-spa.layout :title="'Edit '.$service->service_name" :subtitle="$service->service_id">
    <div class="space-y-4">
        <flux:button icon="arrow-left" :href="route('services.show', $service)">Back to service details</flux:button>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:text>The edit form is built in Task 6.</flux:text>
        </div>
    </div>
</x-spa.layout>