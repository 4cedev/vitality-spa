<x-spa.layout title="Prepare Salary" subtitle="Calculate and save an employee's salary for a pay period">
    <div class="space-y-6">
        <flux:button icon="arrow-left" :href="route('salaries.index')">Back to Salary Records</flux:button>

        <livewire:salaries.create />
    </div>
</x-spa.layout>