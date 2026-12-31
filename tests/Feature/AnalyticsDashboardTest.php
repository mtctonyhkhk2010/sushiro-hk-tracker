<?php

use App\Enums\StoreStatus;
use App\Livewire\ShowStatistic;
use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Services\StoreAnalyticsService;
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
    $lowSampleCutoffStore = createAnalyticsTestStore(991004, '偶爾停飛店', '九龍');

    // Seed 14 consecutive days in 2031 so 7d compares [2031-05-08..14] vs [2031-05-01..07]
    $start = CarbonImmutable::parse('2031-05-01');

    for ($dayOffset = 0; $dayOffset < 14; $dayOffset++) {
        $date = $start->addDays($dayOffset);
        $isCurrent = $dayOffset >= 7;

        // Busy store: high wait groups, consistent early cutoff (19:20)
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

        // Low-sample cutoff store: only 1 early cutoff in the current 7d window (18:00) + closed day with 0 peak
        StoreDailyStat::create([
            'store_id' => $lowSampleCutoffStore->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            'avg_wait_group' => $dayOffset === 13 ? 0.0 : 25.0,
            'peak_wait_group' => $dayOffset === 13 ? 0 : 70, // closed on day 13!
            'peak_hour' => $dayOffset === 13 ? null : 19,
            'avg_wait_time' => $dayOffset === 13 ? 0.0 : 22.0,
            'peak_wait_time' => $dayOffset === 13 ? 0 : 60,
            'lunch_avg_wait_group' => null, // missing lunch data stays null!
            'lunch_avg_wait_time' => null,
            'tea_avg_wait_group' => 10.0,
            'tea_avg_wait_time' => 10.0,
            'dinner_avg_wait_group' => 40.0,
            'dinner_avg_wait_time' => 35.0,
            'quick_wait_rate' => $dayOffset === 13 ? 100.0 : 50.0,
            'cutoff_time' => $dayOffset === 8 ? '18:00:00' : null,
            'cutoff_minutes' => $dayOffset === 8 ? 1080 : null,
        ]);
    }

    return [$busyStore, $fastStore, $risingStore, $lowSampleCutoffStore];
}

it('renders the analytics dashboard route and removes the old Autodesk test route', function () {
    $this->get('/statistic')
        ->assertSuccessful()
        ->assertSeeLivewire(ShowStatistic::class)
        ->assertSee('<title>壽記數據分析 - 壽記追蹤器</title>', false)
        ->assertSee('壽記數據分析')
        ->assertSee('data-testid="theme-toggle"', false);

    $this->get('/')
        ->assertSuccessful()
        ->assertSee('<title>壽記追蹤器</title>', false)
        ->assertSee('data-testid="theme-toggle"', false);
    $this->get('/test3d')->assertNotFound();
});

it('sanitizes arbitrary long region query params without 500s or cache errors', function () {
    seedAnalyticsWindow();

    $longRegion = str_repeat('a', 300);

    $this->get('/statistic?region='.$longRegion.'&range=bogus')
        ->assertSuccessful();

    Livewire::withQueryParams(['region' => $longRegion, 'range' => '30d'])
        ->test(ShowStatistic::class)
        ->assertSet('region', 'all')
        ->assertSet('range', '28d');
});

it('ranks branches accurately across modes, enforces cutoff minimum samples, and excludes closed days', function () {
    [$busyStore, $fastStore, $risingStore, $lowSampleCutoffStore] = seedAnalyticsWindow();

    $component = Livewire::test(ShowStatistic::class)
        ->call('setRange', '7d')
        ->assertSee('超爆旺角店')
        ->assertSee('極速港島店')
        ->assertSee('急升新界店');

    // Busiest mode: busyStore #1; closed day on lowSampleCutoffStore excluded (days_tracked = 6, avg = 25.0 not diluted!)
    $busiestRows = $component->instance()->filteredLeaderboard();
    $lowSampleRow = collect($busiestRows)->firstWhere('store_id', $lowSampleCutoffStore->id);

    expect($busiestRows[0]['store_id'])->toBe($busyStore->id)
        ->and($busiestRows[0]['rank'])->toBe(1)
        ->and($busiestRows[0]['avg_cutoff_formatted'])->toBe('19:20')
        ->and($lowSampleRow['days_tracked'])->toBe(6)
        ->and($lowSampleRow['avg_wait_group'])->toBe(25.0)
        ->and($lowSampleRow['quick_wait_rate'])->toBe(50.0);

    // Cutoff mode: busyStore #1 (19:20 with 7 cutoffs), NOT lowSampleCutoffStore (18:00 with only 1 cutoff!)
    $component->call('setMode', 'cutoff')
        ->assertSee('未達最低門檻（最少 2 日及停飛率 10%）');
    $cutoffRows = $component->instance()->filteredLeaderboard();
    $lowSampleCutoffRow = collect($cutoffRows)->firstWhere('store_id', $lowSampleCutoffStore->id);

    expect($cutoffRows[0]['store_id'])->toBe($busyStore->id)
        ->and($lowSampleCutoffRow['cutoff_low_sample'])->toBeTrue()
        ->and($lowSampleCutoffRow['rank'])->toBeGreaterThan($cutoffRows[2]['rank']);

    // Fastest mode with lunch filter: null lunch data sorts LAST, never first as 0.0
    $component->call('setMode', 'fastest')->set('mealPeriod', 'lunch');
    $lunchFastestRows = $component->instance()->filteredLeaderboard();

    expect($lunchFastestRows[0]['store_id'])->toBe($fastStore->id)
        ->and(end($lunchFastestRows)['store_id'])->toBe($lowSampleCutoffStore->id)
        ->and(end($lunchFastestRows)['avg_wait_time'])->toBeNull();

    // Trending & Efficiency modes
    $component->set('mealPeriod', 'all')->call('setMode', 'trending');
    expect($component->instance()->filteredLeaderboard()[0]['store_id'])->toBe($risingStore->id)
        ->and($component->instance()->filteredLeaderboard()[0]['wait_group_delta_pct'])->toBe(100.0);

    $component->call('setMode', 'efficiency');
    expect($component->instance()->filteredLeaderboard()[0]['store_id'])->toBe($risingStore->id)
        ->and($component->instance()->filteredLeaderboard()[0]['mins_per_group'])->toBe(0.5);

    // Turning compare off clears leaderboard deltas & rank changes
    $component->set('compare', false);
    $noCompareRow = $component->instance()->filteredLeaderboard()[0];
    expect($noCompareRow['wait_group_delta_pct'])->toBeNull()
        ->and($noCompareRow['rank_change'])->toBeNull();

    // Switching to all-time and back preserves the user's compare toggle state
    $component->set('compare', true)
        ->call('setRange', 'all')
        ->assertSet('compare', true)
        ->call('setRange', '7d')
        ->assertSet('compare', true);
});

it('excludes partial today before closing hour and includes today after closing hour', function () {
    $store = createAnalyticsTestStore(991009, '今日測試店', '九龍');

    // Seed yesterday (2031-06-09) and today (2031-06-10)
    foreach (['2031-06-09' => 50.0, '2031-06-10' => 5.0] as $dateStr => $avgWg) {
        StoreDailyStat::create([
            'store_id' => $store->id,
            'stat_date' => $dateStr,
            'day_of_week' => CarbonImmutable::parse($dateStr)->dayOfWeek,
            'sample_count' => 10,
            'active_hours' => 10,
            'avg_wait_group' => $avgWg,
            'peak_wait_group' => (int) $avgWg,
            'peak_hour' => 19,
            'avg_wait_time' => $avgWg,
            'peak_wait_time' => (int) $avgWg,
            'quick_wait_rate' => 20.0,
        ]);
    }

    $svc = app(StoreAnalyticsService::class);

    // At 11:30 AM on 2031-06-10, today is incomplete and excluded
    $this->travelTo(CarbonImmutable::parse('2031-06-10 11:30:00'));
    Cache::flush();
    expect($svc->resolveDataBounds()['latest']->toDateString())->toBe('2031-06-09');

    // At 22:05 PM on 2031-06-10, today is completed and included
    $this->travelTo(CarbonImmutable::parse('2031-06-10 22:05:00'));
    Cache::flush();
    expect($svc->resolveDataBounds()['latest']->toDateString())->toBe('2031-06-10');
});

it('dispatches trend chart updates with accurate payloads when metric, breakdown, or filters change', function () {
    seedAnalyticsWindow();

    Livewire::test(ShowStatistic::class)
        ->call('setRange', '7d')
        ->assertDispatched('analytics-trend-updated', fn (string $name, array $params): bool => ($params['trend']['metric'] ?? null) === 'wait_group'
            && count($params['trend']['series'] ?? []) === 2)
        ->call('setTrendMetric', 'cutoff')
        ->assertDispatched('analytics-trend-updated', fn (string $name, array $params): bool => ($params['trend']['metric'] ?? null) === 'cutoff')
        ->call('setTrendBreakdown', 'region')
        ->assertDispatched('analytics-trend-updated', fn (string $name, array $params): bool => ($params['trend']['breakdown'] ?? null) === 'region');
});

it('filters hall of fame records by year and sanitizes invalid year parameters', function () {
    $storeA = createAnalyticsTestStore(991021, '紀錄旺角店', '九龍');
    $storeB = createAnalyticsTestStore(991022, '紀錄荃灣店', '新界');

    StoreDailyStat::create([
        'store_id' => $storeA->id,
        'stat_date' => '2030-08-15',
        'day_of_week' => 4,
        'sample_count' => 40,
        'active_hours' => 11,
        'avg_wait_group' => 120.0,
        'peak_wait_group' => 980,
        'peak_hour' => 19,
        'avg_wait_time' => 110.0,
        'peak_wait_time' => 1600,
        'quick_wait_rate' => 10.0,
        'cutoff_time' => '18:10:00',
        'cutoff_minutes' => 1090,
    ]);

    StoreDailyStat::create([
        'store_id' => $storeB->id,
        'stat_date' => '2031-08-15',
        'day_of_week' => 5,
        'sample_count' => 40,
        'active_hours' => 11,
        'avg_wait_group' => 95.0,
        'peak_wait_group' => 840,
        'peak_hour' => 13,
        'avg_wait_time' => 90.0,
        'peak_wait_time' => 1500,
        'quick_wait_rate' => 15.0,
        'cutoff_time' => '17:50:00',
        'cutoff_minutes' => 1070,
    ]);

    // Invalid year sanitizes to 'all'
    Livewire::withQueryParams(['hofYear' => '9999'])
        ->test(ShowStatistic::class)
        ->assertSet('hofYear', 'all');

    $component = Livewire::test(ShowStatistic::class);

    // Filter to 2030 -> shows storeA (980)
    $component->call('setHofYear', '2030')
        ->assertSet('hofYear', '2030')
        ->assertSee('2030 年紀錄');

    $hof2030 = $component->instance()->hallOfFame();
    expect($hof2030['year'])->toBe('2030')
        ->and($hof2030['highest_wait_group']['store_id'])->toBe($storeA->id)
        ->and($hof2030['highest_wait_group']['value'])->toBe(980);

    // Filter to 2031 -> shows storeB (840)
    $component->call('setHofYear', '2031')
        ->assertSet('hofYear', '2031')
        ->assertSee('2031 年紀錄');

    $hof2031 = $component->instance()->hallOfFame();
    expect($hof2031['year'])->toBe('2031')
        ->and($hof2031['highest_wait_group']['store_id'])->toBe($storeB->id)
        ->and($hof2031['highest_wait_group']['value'])->toBe(840);
});
