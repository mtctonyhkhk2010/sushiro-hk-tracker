<?php

use App\Enums\StoreStatus;
use App\Livewire\ShowStatistic;
use App\Models\Store;
use App\Models\StoreDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use MatanYadaev\EloquentSpatial\Objects\Point;

uses(DatabaseTransactions::class);

beforeEach(function () {
    Cache::flush();
});

function createAnalyticsTestStore(int $remoteId, string $name, string $region): Store
{
    return Store::create([
        'sushiro_store_id' => $remoteId,
        'name' => ['zh_HK' => $name],
        'status' => StoreStatus::Open,
        'address' => 'Test Address',
        'region' => $region,
        'location' => new Point(22.3193, 114.1694),
        'store_queue' => [],
        'wait_group' => 0,
        'wait_time' => 0,
        'local_ticketing_status' => true,
    ]);
}

function seedAnalyticsWindow(): array
{
    $busyStore = createAnalyticsTestStore(991001, '超爆旺角店', '九龍');
    $fastStore = createAnalyticsTestStore(991002, '極速港島店', '香港島');
    $risingStore = createAnalyticsTestStore(991003, '急升新界店', '新界');

    // Seed 14 consecutive days in 2031 so 7d compares [2031-05-08..14] vs [2031-05-01..07]
    $start = CarbonImmutable::parse('2031-05-01');

    for ($dayOffset = 0; $dayOffset < 14; $dayOffset++) {
        $date = $start->addDays($dayOffset);
        $isCurrent = $dayOffset >= 7;

        // Busy store: high wait groups, early cutoff (19:20)
        StoreDailyStat::create([
            'store_id' => $busyStore->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            'avg_wait_group' => $isCurrent ? 90.0 : 80.0,
            'peak_wait_group' => $isCurrent ? 220 : 190,
            'peak_hour' => 19,
            'avg_wait_time' => $isCurrent ? 90.0 : 80.0,
            'peak_wait_time' => 180,
            'lunch_avg_wait_group' => 45.0,
            'lunch_avg_wait_time' => 40.0,
            'tea_avg_wait_group' => 25.0,
            'tea_avg_wait_time' => 20.0,
            'dinner_avg_wait_group' => $isCurrent ? 140.0 : 120.0,
            'dinner_avg_wait_time' => 130.0,
            'quick_wait_rate' => 15.0,
            'cutoff_time' => '19:20:00',
            'cutoff_minutes' => 1160,
        ]);

        // Fast store: very low wait time, high quick_wait_rate, late cutoff (21:00)
        StoreDailyStat::create([
            'store_id' => $fastStore->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            'avg_wait_group' => 15.0,
            'peak_wait_group' => 40,
            'peak_hour' => 19,
            'avg_wait_time' => 9.0,
            'peak_wait_time' => 25,
            'lunch_avg_wait_group' => 8.0,
            'lunch_avg_wait_time' => 6.0,
            'tea_avg_wait_group' => 4.0,
            'tea_avg_wait_time' => 3.0,
            'dinner_avg_wait_group' => 25.0,
            'dinner_avg_wait_time' => 15.0,
            'quick_wait_rate' => 88.0,
            'cutoff_time' => '21:00:00',
            'cutoff_minutes' => 1260,
        ]);

        // Rising store: doubles in current period (+100%), best mins_per_group (0.5)
        StoreDailyStat::create([
            'store_id' => $risingStore->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            'avg_wait_group' => $isCurrent ? 60.0 : 30.0,
            'peak_wait_group' => 140,
            'peak_hour' => 19,
            'avg_wait_time' => $isCurrent ? 30.0 : 18.0,
            'peak_wait_time' => 70,
            'lunch_avg_wait_group' => 30.0,
            'lunch_avg_wait_time' => 15.0,
            'tea_avg_wait_group' => 20.0,
            'tea_avg_wait_time' => 10.0,
            'dinner_avg_wait_group' => 90.0,
            'dinner_avg_wait_time' => 45.0,
            'quick_wait_rate' => 45.0,
            'cutoff_time' => '20:30:00',
            'cutoff_minutes' => 1230,
        ]);
    }

    return [$busyStore, $fastStore, $risingStore];
}

it('renders the analytics dashboard route successfully', function () {
    $this->get('/statistic')
        ->assertSuccessful()
        ->assertSeeLivewire(ShowStatistic::class)
        ->assertSee('壽記數據分析');
});

it('ranks branches accurately across all leaderboard modes and supports filtering', function () {
    [$busyStore, $fastStore, $risingStore] = seedAnalyticsWindow();

    $component = Livewire::test(ShowStatistic::class)
        ->call('setRange', '7d')
        ->assertSee('超爆旺角店')
        ->assertSee('極速港島店')
        ->assertSee('急升新界店');

    // Busiest mode: busyStore #1
    $busiestRows = $component->instance()->filteredLeaderboard();
    expect($busiestRows[0]['store_id'])->toBe($busyStore->id)
        ->and($busiestRows[0]['rank'])->toBe(1)
        ->and($busiestRows[0]['avg_cutoff_formatted'])->toBe('19:20');

    // Fastest mode: fastStore #1
    $component->call('setMode', 'fastest');
    $fastestRows = $component->instance()->filteredLeaderboard();
    expect($fastestRows[0]['store_id'])->toBe($fastStore->id);

    // Cutoff mode: busyStore #1 (19:20 earliest)
    $component->call('setMode', 'cutoff');
    $cutoffRows = $component->instance()->filteredLeaderboard();
    expect($cutoffRows[0]['store_id'])->toBe($busyStore->id);

    // Trending mode: risingStore #1 (+100%)
    $component->call('setMode', 'trending');
    $trendingRows = $component->instance()->filteredLeaderboard();
    expect($trendingRows[0]['store_id'])->toBe($risingStore->id)
        ->and($trendingRows[0]['wait_group_delta_pct'])->toBe(100.0);

    // Efficiency mode: risingStore #1 (30 / 60 = 0.50 mins/group)
    $component->call('setMode', 'efficiency');
    $efficiencyRows = $component->instance()->filteredLeaderboard();
    expect($efficiencyRows[0]['store_id'])->toBe($risingStore->id)
        ->and($efficiencyRows[0]['mins_per_group'])->toBe(0.5);

    // Region filter narrows results to Hong Kong Island only
    $component->set('region', '香港島');
    $hkRows = $component->instance()->filteredLeaderboard();
    expect($hkRows)->toHaveCount(1)
        ->and($hkRows[0]['store_id'])->toBe($fastStore->id);

    // Search filter + all-time range disables comparison
    $component->set('region', 'all')
        ->set('search', '急升')
        ->call('setRange', 'all')
        ->assertSet('compare', false);

    $searched = $component->instance()->filteredLeaderboard();
    expect($searched)->toHaveCount(1)
        ->and($searched[0]['store_id'])->toBe($risingStore->id);
});

it('dispatches trend chart updates when metric, breakdown, or filters change', function () {
    seedAnalyticsWindow();

    Livewire::test(ShowStatistic::class)
        ->call('setRange', '7d')
        ->assertDispatched('analytics-trend-updated')
        ->call('setTrendMetric', 'cutoff')
        ->assertDispatched('analytics-trend-updated')
        ->call('setTrendBreakdown', 'region')
        ->assertDispatched('analytics-trend-updated')
        ->set('mealPeriod', 'dinner')
        ->assertDispatched('analytics-trend-updated');
});
