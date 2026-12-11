<?php

use App\Support\ReportRange;
use Illuminate\Support\Carbon;

function rangeOn(string $preset, string $today = '2026-12-11', string $from = '', string $to = ''): ReportRange
{
    return ReportRange::resolve($preset, $from, $to, Carbon::parse($today.' 15:00:00'));
}

test('the presets are today, this week, this month and a custom range', function () {
    expect(ReportRange::PRESETS)->toBe([
        'today' => 'Today',
        'this_week' => 'This Week',
        'this_month' => 'This Month',
        'custom' => 'Custom Range',
    ])->and(ReportRange::DEFAULT_PRESET)->toBe('this_month');
});

test('today covers just today', function () {
    $range = rangeOn('today');

    expect($range->isValid())->toBeTrue()
        ->and($range->error)->toBeNull()
        ->and($range->preset)->toBe('today')
        ->and($range->from)->toBe('2026-12-11')
        ->and($range->to)->toBe('2026-12-11')
        ->and($range->days())->toBe(1);
});

test('this week runs from monday to sunday', function () {
    $cases = [
        // [today, monday, sunday]
        ['2026-12-11', '2026-12-07', '2026-12-13'],   // a Friday
        ['2026-12-07', '2026-12-07', '2026-12-13'],   // a Monday
        ['2026-12-06', '2026-11-30', '2026-12-06'],   // a Sunday belongs to the week before
        ['2027-01-01', '2026-12-28', '2027-01-03'],   // a week that crosses the new year
    ];

    foreach ($cases as [$today, $monday, $sunday]) {
        $range = rangeOn('this_week', $today);

        expect($range->from)->toBe($monday)->and($range->to)->toBe($sunday)->and($range->days())->toBe(7);
    }
});

test('this month runs from the first to the last day, including leap years', function () {
    foreach ([
        ['2026-12-11', '2026-12-01', '2026-12-31', 31],
        ['2026-11-30', '2026-11-01', '2026-11-30', 30],
        ['2027-02-15', '2027-02-01', '2027-02-28', 28],
        ['2028-02-10', '2028-02-01', '2028-02-29', 29],
    ] as [$today, $from, $to, $days]) {
        $range = rangeOn('this_month', $today);

        expect($range->from)->toBe($from)->and($range->to)->toBe($to)->and($range->days())->toBe($days);
    }
});

test('an unknown preset falls back to this month', function () {
    $range = rangeOn('nonsense');

    expect($range->preset)->toBe('this_month')->and($range->from)->toBe('2026-12-01')->and($range->to)->toBe('2026-12-31');
});

test('a preset ignores any dates that were typed', function () {
    $range = rangeOn('today', '2026-12-11', '2020-01-01', '2020-01-31');

    expect($range->from)->toBe('2026-12-11')->and($range->to)->toBe('2026-12-11');
});

test('a custom range uses the dates given, trimmed', function () {
    $range = rangeOn('custom', '2026-12-11', ' 2026-11-01 ', '2026-11-30 ');

    expect($range->isValid())->toBeTrue()
        ->and($range->preset)->toBe('custom')
        ->and($range->from)->toBe('2026-11-01')
        ->and($range->to)->toBe('2026-11-30')
        ->and($range->days())->toBe(30);
});

test('a custom range of a single day is valid', function () {
    $range = rangeOn('custom', '2026-12-11', '2026-11-15', '2026-11-15');

    expect($range->isValid())->toBeTrue()->and($range->days())->toBe(1);
});

test('a custom range can reach into the future', function () {
    expect(rangeOn('custom', '2026-12-11', '2026-12-01', '2026-12-31')->isValid())->toBeTrue();
});

test('both custom dates are required', function () {
    foreach ([['', ''], ['2026-11-01', ''], ['', '2026-11-30'], ['   ', '   ']] as [$from, $to]) {
        $range = rangeOn('custom', '2026-12-11', $from, $to);

        expect($range->isValid())->toBeFalse()
            ->and($range->error)->toBe('Choose both a start date and an end date.')
            ->and($range->from)->toBe('')
            ->and($range->days())->toBe(0)
            ->and($range->label())->toBe('');
    }
});

test('custom dates must be real calendar dates', function () {
    foreach ([['2026-02-31', '2026-03-15'], ['not a date', '2026-03-15'], ['2026-03-01', '2026/03/15'], ['2026-13-01', '2026-13-05'], ['26-03-01', '26-03-15']] as [$from, $to]) {
        expect(rangeOn('custom', '2026-12-11', $from, $to)->error)->toBe('Enter valid dates, for example 2026-12-31.');
    }
});

test('custom dates must be between 2000 and 2099', function () {
    foreach ([['1999-12-31', '2000-01-05'], ['2099-12-01', '2100-01-01'], ['1990-01-01', '1990-01-05'], ['2100-01-01', '2100-02-01']] as [$from, $to]) {
        expect(rangeOn('custom', '2026-12-11', $from, $to)->error)->toBe('Dates must be between 2000 and 2099.');
    }

    expect(rangeOn('custom', '2026-12-11', '2000-01-01', '2099-12-31')->isValid())->toBeTrue();
});

test('the start date cannot be after the end date', function () {
    $range = rangeOn('custom', '2026-12-11', '2026-11-30', '2026-11-01');

    expect($range->isValid())->toBeFalse()->and($range->error)->toBe('The start date cannot be after the end date.');
});

test('the period starts at the first moment of the first day and ends at the last moment of the last day', function () {
    $range = rangeOn('custom', '2026-12-11', '2026-11-01', '2026-11-30');

    expect($range->startString())->toBe('2026-11-01 00:00:00')
        ->and($range->endString())->toBe('2026-11-30 23:59:59');

    expect(rangeOn('custom', '2026-12-11', '', '')->startString())->toBe('');
});

test('the label shows the dates and collapses a single day', function () {
    expect(rangeOn('custom', '2026-12-11', '2026-11-01', '2026-11-30')->label())->toBe('Nov 1, 2026 to Nov 30, 2026')
        ->and(rangeOn('today')->label())->toBe('Dec 11, 2026')
        ->and(rangeOn('this_week')->label())->toBe('Dec 7, 2026 to Dec 13, 2026');
});

test('the default range is this month in the application timezone', function () {
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', config('app.timezone')));

    $range = ReportRange::resolve();

    expect($range->preset)->toBe('this_month')->and($range->from)->toBe('2026-12-01')->and($range->to)->toBe('2026-12-31');

    expect(ReportRange::resolve('today')->from)->toBe('2026-12-31');
});