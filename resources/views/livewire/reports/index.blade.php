@php
    $current = $this->currentReport;
    $meta = \App\Livewire\Reports\Index::REPORTS[$current];
    $range = $this->range;
@endphp

<div class="space-y-6">
    <nav class="flex flex-wrap items-center gap-2" aria-label="Report types">
        @foreach (\App\Livewire\Reports\Index::REPORTS as $key => $report)
            <flux:button size="sm" :variant="$current === $key ? 'primary' : 'filled'"
                wire:click="$set('report', '{{ $key }}')">{{ $report['label'] }}</flux:button>
        @endforeach
    </nav>

    {{-- The period shared by every report --}}
    <x-reports.date-filter :range="$range" />

    <x-reports.section :title="$meta['title']" :description="$meta['description']" :basis="$meta['basis']">
        @if ($range->isValid())
            {{-- A new period or report starts fresh, so its paging starts from page 1 --}}
            @if ($current === 'income')
                <livewire:reports.income :from="$range->from" :to="$range->to" :key="'income-'.$range->from.'-'.$range->to" />
            @elseif ($current === 'expenses')
                <livewire:reports.expenses :from="$range->from" :to="$range->to" :key="'expenses-'.$range->from.'-'.$range->to" />
            @elseif ($current === 'salary')
                <livewire:reports.salary :from="$range->from" :to="$range->to" :key="'salary-'.$range->from.'-'.$range->to" />
            @else
                <livewire:reports.summary :from="$range->from" :to="$range->to" :key="'summary-'.$range->from.'-'.$range->to" />
            @endif
        @endif
    </x-reports.section>
</div>