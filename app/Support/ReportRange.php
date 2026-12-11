<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one place where a report period is worked out and checked. Every report
 * uses it, so they all treat dates the same way: from the start of the first day
 * to the end of the last day (app timezone), both days included.
 */
final class ReportRange
{
    public const PRESETS = [
        'today' => 'Today',
        'this_week' => 'This Week',
        'this_month' => 'This Month',
        'custom' => 'Custom Range',
    ];

    public const DEFAULT_PRESET = 'this_month';
    public const EARLIEST = '2000-01-01';
    public const LATEST = '2099-12-31';

    private function __construct(
        public readonly string $preset,
        public readonly string $from,
        public readonly string $to,
        public readonly ?string $error,
    ) {}

    /**
     * $from and $to are only used for the custom range. $today is for tests.
     */
    public static function resolve(
        string $preset = self::DEFAULT_PRESET,
        string $from = '',
        string $to = '',
        ?CarbonInterface $today = null,
    ): self {
        $preset = array_key_exists($preset, self::PRESETS) ? $preset : self::DEFAULT_PRESET;

        if ($preset !== 'custom') {
            [$start, $end] = self::presetDates($preset, $today);

            return new self($preset, $start, $end, null);
        }

        $from = trim($from);
        $to = trim($to);

        if ($from === '' || $to === '') {
            return new self('custom', '', '', 'Choose both a start date and an end date.');
        }

        $start = self::parse($from);
        $end = self::parse($to);

        if ($start === null || $end === null) {
            return new self('custom', '', '', 'Enter valid dates, for example 2026-12-31.');
        }

        if ($start < self::EARLIEST || $end > self::LATEST || $start > self::LATEST || $end < self::EARLIEST) {
            return new self('custom', '', '', 'Dates must be between 2000 and 2099.');
        }

        if ($start > $end) {
            return new self('custom', '', '', 'The start date cannot be after the end date.');
        }

        return new self('custom', $start, $end, null);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function presetDates(string $preset, ?CarbonInterface $today): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', ($today ?? now())->format('Y-m-d'), config('app.timezone'));

        return match ($preset) {
            'today' => [$day->format('Y-m-d'), $day->format('Y-m-d')],
            'this_week' => [
                $day->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'),
                $day->endOfWeek(CarbonInterface::SUNDAY)->format('Y-m-d'),
            ],
            default => [$day->startOfMonth()->format('Y-m-d'), $day->endOfMonth()->format('Y-m-d')],
        };
    }

    // Only a real calendar date counts, so 2026-02-31 is refused.
    private static function parse(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    public function isValid(): bool
    {
        return $this->error === null;
    }

    // The first and last moment of the period, ready for date and time columns.
    public function startString(): string
    {
        return $this->isValid() ? $this->from.' 00:00:00' : '';
    }

    public function endString(): string
    {
        return $this->isValid() ? $this->to.' 23:59:59' : '';
    }

    // The number of days in the period, both ends included.
    public function days(): int
    {
        if (! $this->isValid()) {
            return 0;
        }

        return (int) round(CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to))) + 1;
    }

    public function label(): string
    {
        if (! $this->isValid()) {
            return '';
        }

        $start = CarbonImmutable::parse($this->from)->format('M j, Y');

        return $this->from === $this->to ? $start : $start.' to '.CarbonImmutable::parse($this->to)->format('M j, Y');
    }
}