@props(['range'])

<div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Report period">
        @foreach (\App\Support\ReportRange::PRESETS as $key => $label)
            <flux:button size="sm" :variant="$range->preset === $key ? 'primary' : 'filled'"
                wire:click="setPreset('{{ $key }}')">{{ $label }}</flux:button>
        @endforeach
    </div>

    @if ($range->preset === 'custom')
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-48">
                <flux:input wire:model.live="dateFrom" type="date" label="Report start date"
                    min="{{ \App\Support\ReportRange::EARLIEST }}" max="{{ \App\Support\ReportRange::LATEST }}" />
            </div>

            <div class="w-full sm:w-48">
                <flux:input wire:model.live="dateTo" type="date" label="Report end date"
                    min="{{ \App\Support\ReportRange::EARLIEST }}" max="{{ \App\Support\ReportRange::LATEST }}" />
            </div>
        </div>
    @endif

    @if ($range->isValid())
        <flux:text class="text-sm">Showing {{ $range->label() }} ({{ $range->days() }} {{ Str::plural('day', $range->days()) }})</flux:text>
    @else
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$range->error" />
    @endif
</div>