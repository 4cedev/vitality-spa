<?php

use App\Livewire\Reports\Index as ReportsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The clock is pinned to a Sunday so the week boundaries are easy to check.
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00'));
});

function repFilterPage()
{
    return Livewire::actingAs(User::factory()->admin()->create())->test(ReportsPage::class);
}

test('the page opens on this month and shows the period', function () {
    repFilterPage()
        ->assertSet('preset', 'this_month')
        ->assertSee('Showing Dec 1, 2026 to Dec 31, 2026 (31 days)')
        ->assertSee('Today')
        ->assertSee('This Week')
        ->assertSee('This Month')
        ->assertSee('Custom Range')
        ->assertDontSee('Report start date');
});

test('each preset shows the dates it covers', function () {
    repFilterPage()->call('setPreset', 'today')
        ->assertSet('preset', 'today')
        ->assertSee('Showing Dec 6, 2026 (1 day)');

    repFilterPage()->call('setPreset', 'this_week')
        ->assertSet('preset', 'this_week')
        ->assertSee('Showing Nov 30, 2026 to Dec 6, 2026 (7 days)');

    repFilterPage()->call('setPreset', 'today')->call('setPreset', 'this_month')
        ->assertSee('Showing Dec 1, 2026 to Dec 31, 2026 (31 days)');
});

test('an unknown preset is ignored', function () {
    repFilterPage()->call('setPreset', 'nonsense')->assertSet('preset', 'this_month');
});

test('the custom range shows the date boxes, prefilled with the period on screen', function () {
    repFilterPage()
        ->call('setPreset', 'custom')
        ->assertSet('preset', 'custom')
        ->assertSet('dateFrom', '2026-12-01')
        ->assertSet('dateTo', '2026-12-31')
        ->assertSee('Report start date')
        ->assertSee('Report end date');

    repFilterPage()->call('setPreset', 'today')->call('setPreset', 'custom')
        ->assertSet('dateFrom', '2026-12-06')
        ->assertSet('dateTo', '2026-12-06');
});

test('changing a custom date updates the period straight away', function () {
    repFilterPage()
        ->call('setPreset', 'custom')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-30')
        ->assertSee('Showing Nov 1, 2026 to Nov 30, 2026 (30 days)');
});

test('an invalid custom range shows a message and hides the report', function () {
    repFilterPage()
        ->call('setPreset', 'custom')
        ->set('dateFrom', '2026-12-20')
        ->set('dateTo', '2026-12-10')
        ->assertSee('The start date cannot be after the end date.')
        ->assertDontSee('Net service income')
        ->assertDontSee('Showing Dec');

    repFilterPage()->call('setPreset', 'custom')->set('dateFrom', '')
        ->assertSee('Choose both a start date and an end date.')
        ->assertDontSee('Net service income');

    repFilterPage()->call('setPreset', 'custom')->set('dateFrom', '2026-02-31')
        ->assertSee('Enter valid dates, for example 2026-12-31.');

    repFilterPage()->call('setPreset', 'custom')->set('dateFrom', '1990-01-01')->set('dateTo', '1990-02-01')
        ->assertSee('Dates must be between 2000 and 2099.');
});

test('going back to a preset clears the custom dates', function () {
    repFilterPage()
        ->call('setPreset', 'custom')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-15')
        ->call('setPreset', 'today')
        ->assertSet('dateFrom', '')
        ->assertSet('dateTo', '')
        ->assertSee('Showing Dec 6, 2026 (1 day)')
        ->assertDontSee('Report start date');
});

test('the period is kept in the page address', function () {
    Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-15'])
        ->actingAs(User::factory()->admin()->create())
        ->test(ReportsPage::class)
        ->assertSet('preset', 'custom')
        ->assertSet('dateFrom', '2026-11-01')
        ->assertSet('dateTo', '2026-11-15')
        ->assertSee('Showing Nov 1, 2026 to Nov 15, 2026 (15 days)');

    $this->actingAs(User::factory()->admin()->create())
        ->get('/reports?preset=today')
        ->assertOk()
        ->assertSee('Showing Dec 6, 2026 (1 day)');
});

test('an unknown preset in the address falls back to this month, and stray dates are ignored', function () {
    Livewire::withQueryParams(['preset' => 'nonsense'])
        ->actingAs(User::factory()->admin()->create())
        ->test(ReportsPage::class)
        ->assertSee('Showing Dec 1, 2026 to Dec 31, 2026 (31 days)');

    Livewire::withQueryParams(['preset' => 'today', 'from' => '2020-01-01', 'to' => '2020-01-31'])
        ->actingAs(User::factory()->admin()->create())
        ->test(ReportsPage::class)
        ->assertSee('Showing Dec 6, 2026 (1 day)');
});

test('the same period applies to every report tab', function () {
    $page = repFilterPage()->call('setPreset', 'today');

    foreach (array_keys(ReportsPage::REPORTS) as $key) {
        $page->set('report', $key)->assertSee('Showing Dec 6, 2026 (1 day)');
    }
});

test('the report tab and the period are independent', function () {
    repFilterPage()
        ->set('report', 'salary')
        ->call('setPreset', 'this_week')
        ->assertSet('report', 'salary')
        ->assertSee('Salary Report')
        ->assertSee('Showing Nov 30, 2026 to Dec 6, 2026 (7 days)');
});