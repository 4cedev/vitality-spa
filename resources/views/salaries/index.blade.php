<x-spa.layout title="Salary" subtitle="Employee salary records">
    <div class="space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif

        <div class="flex items-center justify-between gap-4">
            <flux:text>Showing the 10 most recent salary records. The full list and details are built in the next task.</flux:text>
            <flux:button variant="primary" icon="plus" :href="route('salaries.create')">Prepare salary</flux:button>
        </div>

        @if ($recent->isEmpty())
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="banknotes" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No salary records yet</flux:heading>
                <flux:text class="mt-1">Prepare a salary once an employee's pay period has ended.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" :href="route('salaries.create')">Prepare salary</flux:button>
            </div>
        @else
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Salary ID</th>
                            <th class="px-4 py-3 font-medium">Employee</th>
                            <th class="px-4 py-3 font-medium">Pay Period</th>
                            <th class="px-4 py-3 text-right font-medium">Net Salary</th>
                            <th class="px-4 py-3 font-medium">Payment</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recent as $salary)
                            <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                <td class="px-4 py-3 font-medium">{{ $salary->salary_id }}</td>
                                <td class="px-4 py-3">{{ $salary->employee->full_name }} <span class="text-zinc-500">({{ $salary->employee->employee_id }})</span></td>
                                <td class="px-4 py-3">{{ $salary->periodLabel() }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-medium">₱{{ number_format($salary->net_salary, 2) }}</td>
                                <td class="px-4 py-3">
                                    <flux:badge :color="$salary->isPaid() ? 'green' : 'amber'">{{ $salary->payment_status->label() }}</flux:badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-spa.layout>