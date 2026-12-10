<x-spa.layout :title="'Edit '.$salary->salary_id" :subtitle="$salary->employee->full_name">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('salaries.show', $salary)">Back to salary record</flux:button>

        <livewire:salaries.edit :record="$salary" />
    </div>
</x-spa.layout>