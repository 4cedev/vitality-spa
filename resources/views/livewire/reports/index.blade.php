@php
    $current = $this->currentReport;
    $meta = \App\Livewire\Reports\Index::REPORTS[$current];
@endphp

<div class="space-y-6">
    <nav class="flex flex-wrap items-center gap-2" aria-label="Report types">
        @foreach (\App\Livewire\Reports\Index::REPORTS as $key => $report)
            <flux:button size="sm" :variant="$current === $key ? 'primary' : 'filled'"
                wire:click="$set('report', '{{ $key }}')">{{ $report['label'] }}</flux:button>
        @endforeach
    </nav>

    {{-- The filter area shared by every report. The date filters are added in the next step. --}}
    <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:text class="text-sm">Date filters are added in the next step. They will apply to every report on this page.</flux:text>
    </div>

    <x-reports.section :title="$meta['title']" :description="$meta['description']" :basis="$meta['basis']">
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
            <flux:icon name="chart-bar" class="mx-auto mb-3 size-10 text-zinc-400" />
            <flux:heading size="lg">{{ $meta['title'] }} is coming next</flux:heading>
            <flux:text class="mt-1">This report is built in Task {{ $meta['built_in'] }}.</flux:text>
        </div>
    </x-reports.section>
</div>