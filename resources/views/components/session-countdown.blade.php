@props(['end' => null, 'start' => null, 'now', 'text', 'up' => false])

{{-- wire:ignore keeps the 30-second list refresh from resetting the ticking countdown. --}}
<div
    wire:ignore
    class="inline-flex items-center gap-2 tabular-nums"
    x-data="{
        end: {{ $end ?? 'null' }},
        start: {{ $start ?? 'null' }},
        offset: {{ $now }} - Date.now(),
        current: Date.now(),
        timer: null,
        fired: false,
        init() {
            this.fired = this.left !== null && this.left <= 0;
            this.timer = setInterval(() => {
                this.current = Date.now();
                if (! this.fired && this.left !== null && this.left <= 0) {
                    this.fired = true;
                    this.$wire.$refresh();
                }
            }, 1000);
        },
        destroy() { clearInterval(this.timer); },
        get serverNow() { return this.current + this.offset; },
        get left() { return this.end === null ? null : Math.floor((this.end - this.serverNow) / 1000); },
        get elapsed() { return this.start === null ? 0 : Math.max(0, Math.floor((this.serverNow - this.start) / 1000)); },
        clock(seconds) {
            seconds = Math.abs(seconds);
            return String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
        },
        get text() {
            if (this.left === null) return 'Running ' + this.clock(this.elapsed);
            if (this.left > 0) return this.clock(this.left) + ' left';
            if (this.left === 0) return 'Time is up';
            return 'Overdue by ' + this.clock(this.left);
        },
        get tone() {
            if (this.left === null) return 'none';
            if (this.left <= 0) return 'late';
            return this.left <= {{ \App\Support\SessionClock::WARNING_SECONDS }} ? 'warn' : 'normal';
        }
    }"
>
    <span
        x-show="tone === 'late'"
        style="{{ $up ? '' : 'display: none' }}"
        class="size-2 shrink-0 animate-pulse rounded-full bg-red-500"
    ></span>

    <span
        x-text="text"
        :class="{
            'text-zinc-800 dark:text-white': tone === 'normal',
            'font-semibold text-amber-600 dark:text-amber-400': tone === 'warn',
            'rounded-md bg-red-50 px-2 py-1 font-semibold text-red-700 dark:bg-red-950 dark:text-red-300': tone === 'late',
            'text-zinc-500': tone === 'none'
        }"
    >{{ $text }}</span>
</div>