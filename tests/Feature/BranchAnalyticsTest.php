<?php

use App\Enums\StoreStatus;
use App\Livewire\ShowStatistic;
use App\Livewire\ShowStoreAnalytics;
use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Models\StoreHourlyStat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use MatanYadaev\EloquentSpatial\Objects\Point;

uses(DatabaseTransactions::class);

beforeEach(function () {
    Cache::flush();
});

function createBranchAnalyticsStore(int $remoteId, string $name, string $region): Store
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

function seedBranchAnalyticsFixtures(): array
{
    $primary = createBranchAnalyticsStore(992001, '深度旺角店', '九龍');
    $rival = createBranchAnalyticsStore(992002, '深度尖沙咀店', '九龍');

    // Seed 20 days in 2032-05 (>= 15 active days for valid monthly rank) + 3 days in 2032-04 (< 15 days -> excluded from monthly best rank!)
    $dates = [];
    for ($d = 1; $d <= 3; $d++) {
        $dates[] = CarbonImmutable::create(2032, 4, $d);
    }
    for ($d = 1; $d <= 20; $d++) {
        $dates[] = CarbonImmutable::create(2032, 5, $d);
    }

    foreach ($dates as $date) {
        $isMay = $date->month === 5;
        $isWeekend = in_array($date->dayOfWeek, [0, 6], true);

        StoreDailyStat::create([
            'store_id' => $primary->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            // In partial April (3 days), primary is higher (120 vs 50) -> should NOT win best_monthly_rank because < 15 days!
            // In full May (20 days), rival (95) beats primary (75) -> primary ranks #2.
            'avg_wait_group' => $isMay ? 75.0 : 120.0,
            'peak_wait_group' => $isWeekend ? 240 : 120,
            'peak_hour' => 19,
            'avg_wait_time' => $isMay ? 60.0 : 95.0,
            'peak_wait_time' => 180,
            'lunch_avg_wait_group' => 30.0,
            'lunch_avg_wait_time' => 25.0,
            'tea_avg_wait_group' => 15.0,
            'tea_avg_wait_time' => 12.0,
            'dinner_avg_wait_group' => 130.0,
            'dinner_avg_wait_time' => 110.0,
            'quick_wait_rate' => 28.0,
            'cutoff_time' => $isWeekend ? '19:30:00' : '20:10:00',
            'cutoff_minutes' => $isWeekend ? 1170 : 1210,
        ]);

        StoreDailyStat::create([
            'store_id' => $rival->id,
            'stat_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeek,
            'sample_count' => 44,
            'active_hours' => 11,
            'avg_wait_group' => $isMay ? 95.0 : 50.0,
            'peak_wait_group' => 260,
            'peak_hour' => 19,
            'avg_wait_time' => 76.0,
            'peak_wait_time' => 200,
            'lunch_avg_wait_group' => 40.0,
            'lunch_avg_wait_time' => 32.0,
            'tea_avg_wait_group' => 20.0,
            'tea_avg_wait_time' => 16.0,
            'dinner_avg_wait_group' => 150.0,
            'dinner_avg_wait_time' => 120.0,
            'quick_wait_rate' => 22.0,
            'cutoff_time' => '20:30:00',
            'cutoff_minutes' => 1230,
        ]);

        // Hourly profiles:
        // 11:00 = 1 group (opening hour -> must be excluded from quietest!)
        // 15:00 = 6 groups on weekdays (real quietest!), 25 on weekends
        // 19:00 = 220 groups on weekends, 95 on weekdays
        // 21:00 = 0 groups (post-cutoff -> must be excluded from quietest!)
        $hourlySamples = [
            11 => [1.0, 1.0],
            12 => [$isWeekend ? 45.0 : 22.0, $isWeekend ? 35.0 : 18.0],
            15 => [$isWeekend ? 25.0 : 6.0, $isWeekend ? 20.0 : 7.0],
            18 => [$isWeekend ? 140.0 : 70.0, $isWeekend ? 110.0 : 55.0],
            19 => [$isWeekend ? 220.0 : 95.0, $isWeekend ? 180.0 : 75.0],
            21 => [0.0, 0.0],
        ];

        foreach ($hourlySamples as $hour => [$wg, $wt]) {
            StoreHourlyStat::create([
                'store_id' => $primary->id,
                'stat_date' => $date->toDateString(),
                'hour' => $hour,
                'day_of_week' => $date->dayOfWeek,
                'sample_count' => 4,
                'avg_wait_group' => $wg,
                'max_wait_group' => (int) ($wg + 10),
                'avg_wait_time' => $wt,
                'max_wait_time' => (int) ($wt + 10),
                'quick_wait_count' => $wt <= 15 ? 4 : 0,
            ]);

            StoreHourlyStat::create([
                'store_id' => $rival->id,
                'stat_date' => $date->toDateString(),
                'hour' => $hour,
                'day_of_week' => $date->dayOfWeek,
                'sample_count' => 4,
                'avg_wait_group' => round($wg * 1.1, 1),
                'max_wait_group' => (int) ($wg * 1.2),
                'avg_wait_time' => round($wt * 1.1, 1),
                'max_wait_time' => (int) ($wt * 1.2),
                'quick_wait_count' => ($wt * 1.1) <= 15 ? 4 : 0,
            ]);
        }
    }

    return [$primary, $rival];
}

it('renders the branch analytics route and links to it from the live store page', function () {
    [$primary] = seedBranchAnalyticsFixtures();

    $this->get(route('statistic.store', $primary))
        ->assertSuccessful()
        ->assertSeeLivewire(ShowStoreAnalytics::class)
        ->assertSee('<title>深度旺角店 歷史數據分析 - 壽記追蹤器</title>', false)
        ->assertSee('深度旺角店')
        ->assertSee('最佳排隊攻略');

    $this->get(route('store.show', $primary))
        ->assertSuccessful()
        ->assertSee('<title>深度旺角店 - 壽記追蹤器</title>', false)
        ->assertSee(route('statistic.store', $primary));
});

it('renders gracefully for a store with no historical data', function () {
    $emptyStore = createBranchAnalyticsStore(992099, '全新未開業店', '香港島');

    Livewire::test(ShowStoreAnalytics::class, ['store' => $emptyStore])
        ->assertSee('此分店暫時未有足夠的歷史統計數據');
});

it('enforces monthly min-days, excludes opening/post-cutoff hours in best times, respects dayType, and matches leaderboard rank', function () {
    [$primary, $rival] = seedBranchAnalyticsFixtures();

    $branchComponent = Livewire::test(ShowStoreAnalytics::class, ['store' => $primary])
        ->call('setRange', '28d');

    $analytics = $branchComponent->instance()->analytics();

    // Monthly rank must ignore 3-day April (where primary was #1) and only count 20-day May (where primary was #2)
    expect($analytics['has_data'])->toBeTrue()
        ->and($analytics['heatmap']['series'])->toHaveCount(7)
        ->and($analytics['rank_history']['labels'])->toContain('2032-05')
        ->and($analytics['rank_history']['labels'])->not->toContain('2032-04')
        ->and($analytics['summary']['best_monthly_rank'])->toBe(2)
        ->and($analytics['summary']['best_monthly_rank_month'])->toBe('2032-05')
        // Best quietest time must skip 11:00 (1 group) and 21:00 (post-cutoff 0 groups) -> pick 15:00!
        ->and($analytics['best_times']['quietest_overall']['hour'])->toBe('15:00')
        ->and($analytics['best_times']['busiest_overall']['hour'])->toBe('19:00')
        ->and($analytics['cutoff_history']['earliest_ever']['formatted'])->toBe('19:30');

    // Weekday filter must ensure busiest_overall is a weekday (not 週六/週日)
    $branchComponent->set('dayType', 'weekday');
    $weekdayAnalytics = $branchComponent->instance()->analytics();
    expect($weekdayAnalytics['best_times']['busiest_overall']['day_label'])->not->toBeIn(['週六', '週日']);

    // Rank agreement between /statistic leaderboard and /statistic/store/{store} (M4)
    $branchComponent->set('dayType', 'all');
    $branchRank = $branchComponent->instance()->analytics()['summary']['current_rank'];

    $overviewComponent = Livewire::test(ShowStatistic::class)->call('setRange', '28d');
    $overviewRow = collect($overviewComponent->instance()->filteredLeaderboard())->firstWhere('store_id', $primary->id);
    expect($branchRank)->toBe($overviewRow['rank']);

    // Head-to-head comparison against rival branch
    $branchComponent->set('compareTarget', "store:{$rival->id}")
        ->assertDispatched('branch-analytics-updated', fn (string $name, array $params): bool => isset($params['payload']['trend'], $params['payload']['hourly_curve'], $params['payload']['rank_history']))
        ->assertSee('分店單挑對比')
        ->assertSee('深度尖沙咀店');
});

it('dispatches targeted chart updates and redirects when switching branches', function () {
    [$primary, $rival] = seedBranchAnalyticsFixtures();

    Livewire::test(ShowStoreAnalytics::class, ['store' => $primary])
        ->call('setHeatmapMetric', 'wait_time')
        ->assertDispatched('branch-analytics-updated', fn (string $name, array $params): bool => array_keys($params['payload']) === ['heatmap']
            && ($params['payload']['heatmap']['metric'] ?? null) === 'wait_time')
        ->call('setTrendMetric', 'cutoff')
        ->assertDispatched('branch-analytics-updated', fn (string $name, array $params): bool => array_keys($params['payload']) === ['trend']
            && ($params['payload']['trend']['metric'] ?? null) === 'cutoff')
        ->set('dayType', 'weekend')
        ->assertDispatched('branch-analytics-updated', fn (string $name, array $params): bool => array_keys($params['payload']) === ['trend', 'hourly_curve'])
        ->call('switchStore', $rival->id)
        ->assertRedirect(route('statistic.store', [
            'store' => $rival->id,
            'range' => '91d',
            'dayType' => 'weekend',
            'compareTarget' => 'hk_avg',
        ]));
});
