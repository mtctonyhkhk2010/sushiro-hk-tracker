<?php

namespace App\Services;

use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Models\StoreHourlyStat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class BranchAnalyticsService
{
    private const int OPERATING_START_HOUR = 11;

    private const int OPERATING_END_HOUR = 21;

    public const int MIN_MONTHLY_RANK_DAYS = 15;

    /**
     * @var array<string, array{label: string, days: ?int}>
     */
    public const array RANGES = [
        '28d' => ['label' => '最近 4 週', 'days' => 28],
        '91d' => ['label' => '最近 13 週', 'days' => 91],
        '364d' => ['label' => '最近 52 週', 'days' => 364],
        'all' => ['label' => '全部歷史', 'days' => null],
    ];

    /**
     * @var array<int, string>
     */
    public const array WEEKDAY_LABELS = [
        0 => '週日',
        1 => '週一',
        2 => '週二',
        3 => '週三',
        4 => '週四',
        5 => '週五',
        6 => '週六',
    ];

    public function __construct(
        protected StoreAnalyticsService $overviewService,
    ) {}

    public function normalizeRange(string $range, string $default = '91d'): string
    {
        $normalized = $this->overviewService->normalizeRange($range, $default);

        return array_key_exists($normalized, self::RANGES) ? $normalized : $default;
    }

    /**
     * @return list<array{id: int, name: string, region: string}>
     */
    public function storeOptions(): array
    {
        return Cache::remember('analytics:store-options', 3600, fn (): array => Store::query()
            ->orderBy('region')
            ->orderBy('id')
            ->get(['id', 'name', 'region'])
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'region' => $store->region,
            ])
            ->values()
            ->all());
    }

    /**
     * Build the full Phase 3 analytics payload for a single branch.
     *
     * @return array<string, mixed>
     */
    public function getBranchAnalytics(
        Store $store,
        string $range = '91d',
        string $dayType = 'all',
        string $compareTarget = 'hk_avg',
        string $trendMetric = 'wait_group',
        string $heatmapMetric = 'wait_group',
    ): array {
        $range = $this->normalizeRange($range);
        $dayType = $this->overviewService->normalizeDayType($dayType);
        $trendMetric = in_array($trendMetric, ['wait_group', 'wait_time', 'cutoff'], true) ? $trendMetric : 'wait_group';
        $heatmapMetric = in_array($heatmapMetric, ['wait_group', 'wait_time'], true) ? $heatmapMetric : 'wait_group';

        $globalBounds = $this->overviewService->resolveDataBounds();
        $storeBounds = $this->resolveStoreBounds($store->id);

        if ($globalBounds === null || $storeBounds === null) {
            return [
                'has_data' => false,
                'meta' => [],
                'summary' => [],
                'comparison_summary' => null,
                'best_times' => null,
                'heatmap' => ['metric' => $heatmapMetric, 'series' => [], 'max_value' => 0],
                'trend' => ['granularity' => 'day', 'metric' => $trendMetric, 'compare_type' => 'hk_avg', 'labels' => [], 'series' => []],
                'hourly_curve' => ['labels' => [], 'series' => []],
                'rank_history' => ['labels' => [], 'series' => [], 'max_rank' => 46],
                'cutoff_history' => ['labels' => [], 'series' => [], 'earliest_ever' => null],
            ];
        }

        $compare = $this->resolveCompareTarget($store, $compareTarget);
        // Use the shared global date window so ranks match /statistic identically (M4).
        $window = $this->overviewService->resolveWindow($range, $globalBounds['earliest'], $globalBounds['latest'], false);

        $baseCacheKey = sprintf(
            'analytics:branch-base:v2:%d:%s:%s:%s:%s',
            $store->id,
            $globalBounds['latest']->toDateString(),
            $range,
            $dayType,
            $compare['key'],
        );

        $base = Cache::remember($baseCacheKey, 600, function () use (
            $store,
            $storeBounds,
            $window,
            $dayType,
            $compare,
        ): array {
            $summary = $this->aggregateScopeSummary([$store->id], $window['current_start'], $window['current_end'], $dayType);
            $periodRanks = $this->overviewService->computePeriodRankings($window['current_start'], $window['current_end'], $dayType);
            $rankHistory = $this->buildRankHistory($store, $compare['store']);

            $summary['current_rank'] = $periodRanks['ranks'][$store->id] ?? null;
            $summary['total_ranked_stores'] = $periodRanks['total'];
            $summary['best_monthly_rank'] = $rankHistory['best_rank'];
            $summary['best_monthly_rank_month'] = $rankHistory['best_rank_month'];

            $comparisonSummary = $this->buildComparisonSummary($compare, $window['current_start'], $window['current_end'], $dayType, $summary, $periodRanks['ranks']);
            $hourlyCurve = $this->buildHourlyCurve($store, $compare, $window['current_start'], $window['current_end'], $dayType);
            $cutoffHistory = $this->buildCutoffHistory($store, $compare);
            $bestTimes = $this->buildBestTimes($store->id, $window['current_start'], $window['current_end'], $dayType, $summary);

            return [
                'meta' => [
                    'current_start' => $window['current_start']->toDateString(),
                    'current_end' => $window['current_end']->toDateString(),
                    'earliest_date' => $storeBounds['earliest']->toDateString(),
                    'latest_date' => $storeBounds['latest']->toDateString(),
                    'granularity' => $window['granularity'],
                    'days_tracked' => $summary['days_tracked'],
                    'samples_in_range' => $summary['total_samples'],
                    'compare_key' => $compare['key'],
                    'compare_type' => $compare['type'],
                    'compare_label' => $compare['label'],
                    'compare_store' => $compare['store'] !== null ? [
                        'id' => $compare['store']->id,
                        'name' => $compare['store']->name,
                        'region' => $compare['store']->region,
                    ] : null,
                ],
                'summary' => $summary,
                'comparison_summary' => $comparisonSummary,
                'best_times' => $bestTimes,
                'hourly_curve' => $hourlyCurve,
                'rank_history' => $rankHistory,
                'cutoff_history' => $cutoffHistory,
            ];
        });

        $heatmap = Cache::remember(
            sprintf('analytics:branch-heatmap:v2:%d:%s:%s:%s', $store->id, $globalBounds['latest']->toDateString(), $range, $heatmapMetric),
            600,
            fn (): array => $this->buildHeatmap($store->id, $window['current_start'], $window['current_end'], $heatmapMetric),
        );

        $trend = Cache::remember(
            sprintf('analytics:branch-trend:v2:%d:%s:%s:%s:%s:%s', $store->id, $globalBounds['latest']->toDateString(), $range, $dayType, $compare['key'], $trendMetric),
            600,
            fn (): array => $this->buildTrend($store, $compare, $window, $dayType, $trendMetric),
        );

        return [
            'has_data' => true,
            'meta' => $base['meta'],
            'summary' => $base['summary'],
            'comparison_summary' => $base['comparison_summary'],
            'best_times' => $base['best_times'],
            'heatmap' => $heatmap,
            'trend' => $trend,
            'hourly_curve' => $base['hourly_curve'],
            'rank_history' => $base['rank_history'],
            'cutoff_history' => $base['cutoff_history'],
        ];
    }

    /**
     * @return null|array{earliest: CarbonImmutable, latest: CarbonImmutable}
     */
    protected function resolveStoreBounds(int $storeId): ?array
    {
        $query = StoreDailyStat::query()
            ->where('store_id', $storeId)
            ->where('peak_wait_group', '>', 0);

        if (now()->hour < StoreAnalyticsService::CLOSING_HOUR) {
            $query->where('stat_date', '!=', now()->toDateString());
        }

        $row = $query->selectRaw('MIN(stat_date) as min_date, MAX(stat_date) as max_date')->first();

        if ($row === null || $row->min_date === null || $row->max_date === null) {
            return null;
        }

        return [
            'earliest' => CarbonImmutable::parse($row->min_date)->startOfDay(),
            'latest' => CarbonImmutable::parse($row->max_date)->startOfDay(),
        ];
    }

    /**
     * @return array{key: string, type: string, label: string, store: ?Store, store_ids: ?list<int>, region: ?string}
     */
    protected function resolveCompareTarget(Store $store, string $compareTarget): array
    {
        if (str_starts_with($compareTarget, 'store:')) {
            $otherId = (int) substr($compareTarget, 6);
            if ($otherId > 0 && $otherId !== $store->id) {
                $otherStore = Store::query()->find($otherId, ['id', 'name', 'region']);
                if ($otherStore !== null) {
                    return [
                        'key' => 'store:'.$otherStore->id,
                        'type' => 'store',
                        'label' => $otherStore->name,
                        'store' => $otherStore,
                        'store_ids' => [$otherStore->id],
                        'region' => null,
                    ];
                }
            }
        }

        if ($compareTarget === 'region_avg') {
            $regionStoreIds = Store::query()
                ->where('region', $store->region)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            return [
                'key' => 'region_avg',
                'type' => 'region_avg',
                'label' => $store->region.'平均',
                'store' => null,
                'store_ids' => $regionStoreIds,
                'region' => $store->region,
            ];
        }

        return [
            'key' => 'hk_avg',
            'type' => 'hk_avg',
            'label' => '全港平均',
            'store' => null,
            'store_ids' => null,
            'region' => null,
        ];
    }

    protected function applyDayTypeFilter(Builder $query, string $dayType, string $column = 'day_of_week'): Builder
    {
        if ($dayType === 'weekday') {
            $query->whereIn($column, [1, 2, 3, 4, 5]);
        } elseif ($dayType === 'weekend') {
            $query->whereIn($column, [0, 6]);
        }

        return $query;
    }

    /**
     * @param  null|list<int>  $storeIds
     * @return array<string, mixed>
     */
    protected function aggregateScopeSummary(
        ?array $storeIds,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
    ): array {
        $query = StoreDailyStat::query()
            ->where('peak_wait_group', '>', 0)
            ->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()]);

        if ($storeIds !== null) {
            $query->whereIn('store_id', $storeIds);
        }

        $this->applyDayTypeFilter($query, $dayType);

        $row = $query->selectRaw('
                COUNT(*) as days_tracked,
                SUM(sample_count) as total_samples,
                AVG(avg_wait_group) as avg_wait_group,
                MAX(peak_wait_group) as peak_wait_group,
                AVG(avg_wait_time) as avg_wait_time,
                MAX(peak_wait_time) as peak_wait_time,
                AVG(quick_wait_rate) as quick_wait_rate,
                AVG(lunch_avg_wait_group) as lunch_avg_wait_group,
                AVG(dinner_avg_wait_group) as dinner_avg_wait_group,
                AVG(CASE WHEN cutoff_minutes >= ? THEN cutoff_minutes ELSE NULL END) as avg_cutoff_minutes,
                AVG(CASE WHEN cutoff_minutes >= ? AND day_of_week IN (1,2,3,4,5) THEN cutoff_minutes ELSE NULL END) as weekday_cutoff_minutes,
                AVG(CASE WHEN cutoff_minutes >= ? AND day_of_week IN (0,6) THEN cutoff_minutes ELSE NULL END) as weekend_cutoff_minutes,
                SUM(CASE WHEN cutoff_minutes >= ? THEN 1 ELSE 0 END) as evening_cutoff_days,
                SUM(CASE WHEN cutoff_minutes BETWEEN ? AND ? THEN 1 ELSE 0 END) as early_cutoff_days,
                SUM(CASE WHEN cutoff_minutes IS NULL OR cutoff_minutes >= ? THEN 1 ELSE 0 END) as known_evening_days
            ', [
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
            StoreAnalyticsService::EARLY_CUTOFF_MAX_MINUTES,
            StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES,
        ])->first();

        $daysTracked = (int) ($row?->days_tracked ?? 0);
        $knownEveningDays = (int) ($row?->known_evening_days ?? 0);
        $avgWg = $row?->avg_wait_group !== null ? round((float) $row->avg_wait_group, 1) : null;
        $avgWt = $row?->avg_wait_time !== null ? round((float) $row->avg_wait_time, 1) : null;
        $avgCutoff = $row?->avg_cutoff_minutes !== null ? round((float) $row->avg_cutoff_minutes, 1) : null;
        $weekdayCutoff = $row?->weekday_cutoff_minutes !== null ? round((float) $row->weekday_cutoff_minutes, 1) : null;
        $weekendCutoff = $row?->weekend_cutoff_minutes !== null ? round((float) $row->weekend_cutoff_minutes, 1) : null;

        return [
            'days_tracked' => $daysTracked,
            'total_samples' => (int) ($row?->total_samples ?? 0),
            'avg_wait_group' => $avgWg,
            'peak_wait_group' => $daysTracked > 0 ? (int) $row->peak_wait_group : null,
            'avg_wait_time' => $avgWt,
            'peak_wait_time' => $daysTracked > 0 ? (int) $row->peak_wait_time : null,
            'quick_wait_rate' => $row?->quick_wait_rate !== null ? round((float) $row->quick_wait_rate, 1) : null,
            'lunch_avg_wait_group' => $row?->lunch_avg_wait_group !== null ? round((float) $row->lunch_avg_wait_group, 1) : null,
            'dinner_avg_wait_group' => $row?->dinner_avg_wait_group !== null ? round((float) $row->dinner_avg_wait_group, 1) : null,
            'mins_per_group' => ($avgWg !== null && $avgWg >= 1.0 && $avgWt !== null) ? round($avgWt / $avgWg, 2) : null,
            'avg_cutoff_minutes' => $avgCutoff,
            'avg_cutoff_formatted' => StoreAnalyticsService::formatMinutes($avgCutoff),
            'weekday_cutoff_minutes' => $weekdayCutoff,
            'weekday_cutoff_formatted' => StoreAnalyticsService::formatMinutes($weekdayCutoff),
            'weekend_cutoff_minutes' => $weekendCutoff,
            'weekend_cutoff_formatted' => StoreAnalyticsService::formatMinutes($weekendCutoff),
            'evening_cutoff_days' => (int) ($row?->evening_cutoff_days ?? 0),
            'cutoff_frequency_rate' => $knownEveningDays > 0 ? round(((int) ($row?->evening_cutoff_days ?? 0) / $knownEveningDays) * 100, 1) : null,
            'early_cutoff_rate' => $knownEveningDays > 0 ? round(((int) ($row?->early_cutoff_days ?? 0) / $knownEveningDays) * 100, 1) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $compare
     * @param  array<string, mixed>  $branchSummary
     * @param  array<int, int>  $periodRanks
     * @return array<string, mixed>
     */
    protected function buildComparisonSummary(
        array $compare,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
        array $branchSummary,
        array $periodRanks,
    ): array {
        $other = $this->aggregateScopeSummary($compare['store_ids'], $start, $end, $dayType);
        $other['current_rank'] = $compare['store'] !== null ? ($periodRanks[$compare['store']->id] ?? null) : null;
        $other['label'] = $compare['label'];
        $other['wait_group_diff_pct'] = StoreAnalyticsService::percentDelta($branchSummary['avg_wait_group'], $other['avg_wait_group']);
        $other['wait_time_diff_pct'] = StoreAnalyticsService::percentDelta($branchSummary['avg_wait_time'], $other['avg_wait_time']);
        $other['cutoff_diff_minutes'] = ($branchSummary['avg_cutoff_minutes'] !== null && $other['avg_cutoff_minutes'] !== null)
            ? (int) round($branchSummary['avg_cutoff_minutes'] - $other['avg_cutoff_minutes'])
            : null;

        return $other;
    }

    /**
     * Build the full 7x11 crowd heatmap (Monday..Sunday x 11:00..21:00), preserving missing cells as null.
     *
     * @return array{metric: string, series: list<array<string, mixed>>, max_value: float}
     */
    protected function buildHeatmap(
        int $storeId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $heatmapMetric,
    ): array {
        $rows = StoreHourlyStat::query()
            ->where('store_id', $storeId)
            ->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()])
            ->whereBetween('hour', [self::OPERATING_START_HOUR, self::OPERATING_END_HOUR])
            ->whereExists(function ($sub) use ($storeId): void {
                $sub->selectRaw('1')
                    ->from('store_daily_stats')
                    ->whereColumn('store_daily_stats.stat_date', 'store_hourly_stats.stat_date')
                    ->where('store_daily_stats.store_id', $storeId)
                    ->where('store_daily_stats.peak_wait_group', '>', 0);
            })
            ->selectRaw('
                day_of_week,
                hour,
                ROUND(AVG(avg_wait_group), 1) as avg_wg,
                ROUND(AVG(avg_wait_time), 1) as avg_wt,
                MAX(max_wait_group) as peak_wg
            ')
            ->groupBy('day_of_week', 'hour')
            ->get();

        $grid = [];
        foreach ($rows as $row) {
            $grid[(int) $row->day_of_week][(int) $row->hour] = [
                'avg_wg' => (float) $row->avg_wg,
                'avg_wt' => (float) $row->avg_wt,
                'peak_wg' => (int) $row->peak_wg,
            ];
        }

        // ApexCharts draws series[0] at the bottom -> Sun..Mon renders Mon at top, Sun at bottom.
        $dayOrder = [0, 6, 5, 4, 3, 2, 1];
        $series = [];
        $maxVal = 0.0;

        foreach ($dayOrder as $dow) {
            $data = [];
            for ($h = self::OPERATING_START_HOUR; $h <= self::OPERATING_END_HOUR; $h++) {
                $cell = $grid[$dow][$h] ?? null;
                $value = $cell !== null
                    ? ($heatmapMetric === 'wait_time' ? $cell['avg_wt'] : $cell['avg_wg'])
                    : null;

                if ($value !== null && $value > $maxVal) {
                    $maxVal = $value;
                }

                $data[] = [
                    'x' => sprintf('%02d:00', $h),
                    'y' => $value,
                    'avg_wg' => $cell['avg_wg'] ?? null,
                    'avg_wt' => $cell['avg_wt'] ?? null,
                    'peak_wg' => $cell['peak_wg'] ?? null,
                ];
            }

            $series[] = [
                'name' => self::WEEKDAY_LABELS[$dow],
                'data' => $data,
            ];
        }

        return [
            'metric' => $heatmapMetric,
            'series' => $series,
            'max_value' => $maxVal,
        ];
    }

    /**
     * Build actionable visit recommendations: respects dayType, excludes opening hour (11:00) and post-cutoff hours.
     *
     * @param  array<string, mixed>  $summary
     * @return null|array<string, mixed>
     */
    protected function buildBestTimes(
        int $storeId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
        array $summary,
    ): ?array {
        $query = StoreHourlyStat::query()
            ->where('store_id', $storeId)
            ->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()])
            ->whereBetween('hour', [self::OPERATING_START_HOUR, self::OPERATING_END_HOUR])
            ->whereExists(function ($sub) use ($storeId): void {
                $sub->selectRaw('1')
                    ->from('store_daily_stats')
                    ->whereColumn('store_daily_stats.stat_date', 'store_hourly_stats.stat_date')
                    ->where('store_daily_stats.store_id', $storeId)
                    ->where('store_daily_stats.peak_wait_group', '>', 0);
            });

        $this->applyDayTypeFilter($query, $dayType);

        $rows = $query
            ->selectRaw('
                day_of_week,
                hour,
                ROUND(AVG(avg_wait_group), 1) as avg_wg,
                ROUND(AVG(avg_wait_time), 1) as avg_wt
            ')
            ->groupBy('day_of_week', 'hour')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        // Determine the last reliably open ticketing hour based on typical evening cutoff (H5).
        $maxBookableHour = 20;
        $avgCutoffMinutes = $summary['avg_cutoff_minutes'] ?? null;
        $cutoffFreq = $summary['cutoff_frequency_rate'] ?? 0.0;
        if ($avgCutoffMinutes !== null && $cutoffFreq >= 20.0) {
            $typicalCutoffHour = intdiv((int) round($avgCutoffMinutes), 60);
            $maxBookableHour = max(18, min(20, $typicalCutoffHour - 1));
        }

        // Exclude opening hour 11:00 and post-cutoff hours when recommending quiet slots.
        $viableQuietRows = $rows->filter(fn (object $r): bool => (int) $r->hour >= 12 && (int) $r->hour <= $maxBookableHour);
        if ($viableQuietRows->isEmpty()) {
            $viableQuietRows = $rows;
        }

        $quietest = $viableQuietRows->sortBy('avg_wt')->sortBy('avg_wg')->first();
        $busiest = $rows->sortByDesc('avg_wg')->first();

        $byHour = $rows->groupBy('hour')->map(fn (Collection $group, int $hour): array => [
            'hour' => $hour,
            'avg_wg' => round((float) $group->avg('avg_wg'), 1),
            'avg_wt' => round((float) $group->avg('avg_wt'), 1),
        ]);

        // Lunch hours 12..14 (exclude 11:00 opening)
        $quietestLunch = $byHour->filter(fn (array $item): bool => $item['hour'] >= 12 && $item['hour'] <= 14)
            ->sortBy('avg_wg')
            ->first()
            ?? $byHour->filter(fn (array $item): bool => $item['hour'] >= 11 && $item['hour'] <= 14)->sortBy('avg_wg')->first();

        // Dinner hours 18..maxBookableHour (never suggest post-cutoff 21:00!)
        $quietestDinner = $byHour->filter(fn (array $item): bool => $item['hour'] >= 18 && $item['hour'] <= $maxBookableHour)
            ->sortBy('avg_wg')
            ->first();

        $weekendCutoffMins = $summary['weekend_cutoff_minutes'] ?? null;
        $suggestedArrival = $weekendCutoffMins !== null
            ? StoreAnalyticsService::formatMinutes(max(1020.0, $weekendCutoffMins - 45.0))
            : null;

        return [
            'day_type' => $dayType,
            'max_bookable_hour' => sprintf('%02d:00', $maxBookableHour),
            'quietest_overall' => [
                'day_label' => self::WEEKDAY_LABELS[(int) $quietest->day_of_week],
                'hour' => sprintf('%02d:00', (int) $quietest->hour),
                'avg_wait_group' => (float) $quietest->avg_wg,
                'avg_wait_time' => (float) $quietest->avg_wt,
            ],
            'busiest_overall' => [
                'day_label' => self::WEEKDAY_LABELS[(int) $busiest->day_of_week],
                'hour' => sprintf('%02d:00', (int) $busiest->hour),
                'avg_wait_group' => (float) $busiest->avg_wg,
                'avg_wait_time' => (float) $busiest->avg_wt,
            ],
            'quietest_lunch' => $quietestLunch !== null ? [
                'hour' => sprintf('%02d:00', $quietestLunch['hour']),
                'avg_wait_group' => $quietestLunch['avg_wg'],
                'avg_wait_time' => $quietestLunch['avg_wt'],
            ] : null,
            'quietest_dinner' => $quietestDinner !== null ? [
                'hour' => sprintf('%02d:00', $quietestDinner['hour']),
                'avg_wait_group' => $quietestDinner['avg_wg'],
                'avg_wait_time' => $quietestDinner['avg_wt'],
            ] : null,
            'weekend_cutoff_advice' => $weekendCutoffMins !== null ? [
                'avg_cutoff' => StoreAnalyticsService::formatMinutes($weekendCutoffMins),
                'suggested_arrival' => $suggestedArrival,
            ] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $compare
     * @param  array<string, mixed>  $window
     * @return array{granularity: string, metric: string, compare_type: string, labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildTrend(
        Store $store,
        array $compare,
        array $window,
        string $dayType,
        string $trendMetric,
    ): array {
        $granularity = $window['granularity'];
        $metricExpr = match ($trendMetric) {
            'wait_time' => 'ROUND(AVG(avg_wait_time), 1)',
            'cutoff' => 'ROUND(AVG(CASE WHEN cutoff_minutes >= '.StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES.' THEN cutoff_minutes ELSE NULL END), 0)',
            default => 'ROUND(AVG(avg_wait_group), 1)',
        };

        $primaryRows = $this->queryBucketedSeries([$store->id], $window['current_start'], $window['current_end'], $dayType, $granularity, $metricExpr);

        $compareRows = $compare['type'] === 'store'
            ? $this->queryBucketedSeries($compare['store_ids'], $window['current_start'], $window['current_end'], $dayType, $granularity, $metricExpr)
            : Cache::remember(
                sprintf('analytics:bench-trend:v2:%s:%s:%s:%s:%s:%s', $compare['key'], $compare['region'] ?? 'hk', $window['current_start']->toDateString(), $window['current_end']->toDateString(), $dayType, $trendMetric),
                600,
                fn (): array => $this->queryBucketedSeries($compare['store_ids'], $window['current_start'], $window['current_end'], $dayType, $granularity, $metricExpr),
            );

        $buckets = collect(array_unique(array_merge(array_keys($primaryRows), array_keys($compareRows))))
            ->sort()
            ->values()
            ->all();

        $labels = array_map(fn ($bucket): string => $this->formatBucketLabel((string) $bucket, $granularity, $window['current_start']), $buckets);
        $primaryData = array_map(fn ($bucket): ?float => $primaryRows[(string) $bucket] ?? null, $buckets);
        $compareData = array_map(fn ($bucket): ?float => $compareRows[(string) $bucket] ?? null, $buckets);

        return [
            'granularity' => $granularity,
            'metric' => $trendMetric,
            'compare_type' => $compare['type'],
            'labels' => $labels,
            'series' => [
                ['name' => $store->name, 'data' => $primaryData],
                ['name' => $compare['label'], 'data' => $compareData],
            ],
        ];
    }

    /**
     * @param  null|list<int>  $storeIds
     * @return array<string, ?float>
     */
    protected function queryBucketedSeries(
        ?array $storeIds,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
        string $granularity,
        string $metricExpr,
    ): array {
        $startStr = $start->toDateString();
        $query = StoreDailyStat::query()
            ->where('peak_wait_group', '>', 0)
            ->whereBetween('stat_date', [$startStr, $end->toDateString()]);

        if ($storeIds !== null) {
            $query->whereIn('store_id', $storeIds);
        }

        $this->applyDayTypeFilter($query, $dayType);

        if ($granularity === 'week') {
            $rows = $query
                ->selectRaw("FLOOR(DATEDIFF(stat_date, ?) / 7) as bucket, {$metricExpr} as metric_value", [$startStr])
                ->groupBy('bucket')
                ->orderBy('bucket')
                ->get();
        } else {
            $bucketExpr = $granularity === 'month' ? "DATE_FORMAT(stat_date, '%Y-%m')" : 'stat_date';
            $rows = $query
                ->selectRaw("{$bucketExpr} as bucket, {$metricExpr} as metric_value")
                ->groupBy('bucket')
                ->orderBy('bucket')
                ->get();
        }

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->bucket] = $row->metric_value !== null ? (float) $row->metric_value : null;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $compare
     * @return array{labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildHourlyCurve(
        Store $store,
        array $compare,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
    ): array {
        $primaryByHour = $this->queryHourlyProfile([$store->id], $start, $end, $dayType);

        // Cache shared HK/region hourly profile across branches (M9).
        $compareByHour = $compare['type'] === 'store'
            ? $this->queryHourlyProfile($compare['store_ids'], $start, $end, $dayType)
            : Cache::remember(
                sprintf('analytics:bench-hourly:v2:%s:%s:%s:%s:%s', $compare['key'], $compare['region'] ?? 'hk', $start->toDateString(), $end->toDateString(), $dayType),
                600,
                fn (): array => $this->queryHourlyProfile($compare['store_ids'], $start, $end, $dayType),
            );

        $labels = [];
        $primaryData = [];
        $compareData = [];

        for ($h = self::OPERATING_START_HOUR; $h <= self::OPERATING_END_HOUR; $h++) {
            $labels[] = sprintf('%02d:00', $h);
            $primaryData[] = $primaryByHour[$h] ?? null;
            $compareData[] = $compareByHour[$h] ?? null;
        }

        return [
            'labels' => $labels,
            'series' => [
                ['name' => $store->name, 'data' => $primaryData],
                ['name' => $compare['label'], 'data' => $compareData],
            ],
        ];
    }

    /**
     * @param  null|list<int>  $storeIds
     * @return array<int, float>
     */
    protected function queryHourlyProfile(
        ?array $storeIds,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType,
    ): array {
        $query = StoreHourlyStat::query()
            ->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()])
            ->whereBetween('hour', [self::OPERATING_START_HOUR, self::OPERATING_END_HOUR])
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('store_daily_stats')
                    ->whereColumn('store_daily_stats.store_id', 'store_hourly_stats.store_id')
                    ->whereColumn('store_daily_stats.stat_date', 'store_hourly_stats.stat_date')
                    ->where('store_daily_stats.peak_wait_group', '>', 0);
            });

        if ($storeIds !== null) {
            $query->whereIn('store_id', $storeIds);
        }

        $this->applyDayTypeFilter($query, $dayType);

        return $query
            ->selectRaw('hour, ROUND(AVG(avg_wait_group), 1) as avg_wg')
            ->groupBy('hour')
            ->pluck('avg_wg', 'hour')
            ->map(fn ($v): float => (float) $v)
            ->all();
    }

    /**
     * Monthly HK ranks requiring >= MIN_MONTHLY_RANK_DAYS (15) active days per store-month (H3).
     *
     * @return array{
     *     labels: list<string>,
     *     series: list<array<string, mixed>>,
     *     max_rank: int,
     *     best_rank: ?int,
     *     best_rank_month: ?string
     * }
     */
    protected function buildRankHistory(Store $store, ?Store $compareStore): array
    {
        $monthlyRanks = Cache::remember('analytics:monthly-ranks:v2', 1800, function (): array {
            $rows = StoreDailyStat::query()
                ->where('peak_wait_group', '>', 0)
                ->selectRaw("DATE_FORMAT(stat_date, '%Y-%m') as ym, store_id, ROUND(AVG(avg_wait_group), 1) as avg_wg, COUNT(*) as active_days")
                ->groupBy('ym', 'store_id')
                ->having('active_days', '>=', self::MIN_MONTHLY_RANK_DAYS)
                ->orderBy('ym')
                ->orderByDesc('avg_wg')
                ->orderBy('store_id')
                ->get();

            $byMonth = [];
            $maxStores = 0;

            foreach ($rows as $row) {
                $byMonth[(string) $row->ym][] = (int) $row->store_id;
            }

            $rankMatrix = [];
            foreach ($byMonth as $ym => $storeIds) {
                $count = count($storeIds);
                if ($count > $maxStores) {
                    $maxStores = $count;
                }
                foreach ($storeIds as $idx => $sid) {
                    $rankMatrix[$ym][$sid] = $idx + 1;
                }
            }

            return [
                'months' => array_keys($byMonth),
                'matrix' => $rankMatrix,
                'max_rank' => max(1, $maxStores),
            ];
        });

        $labels = [];
        $primaryRanks = [];
        $compareRanks = [];
        $bestRank = null;
        $bestMonth = null;

        foreach ($monthlyRanks['months'] as $ym) {
            $pRank = $monthlyRanks['matrix'][$ym][$store->id] ?? null;
            $cRank = $compareStore !== null ? ($monthlyRanks['matrix'][$ym][$compareStore->id] ?? null) : null;

            if ($pRank === null && $cRank === null) {
                continue;
            }

            $labels[] = $ym;
            $primaryRanks[] = $pRank;

            if ($pRank !== null && ($bestRank === null || $pRank < $bestRank)) {
                $bestRank = $pRank;
                $bestMonth = $ym;
            }

            if ($compareStore !== null) {
                $compareRanks[] = $cRank;
            }
        }

        $series = [
            ['name' => $store->name, 'data' => $primaryRanks],
        ];

        if ($compareStore !== null) {
            $series[] = ['name' => $compareStore->name, 'data' => $compareRanks];
        }

        return [
            'labels' => $labels,
            'series' => $series,
            'max_rank' => $monthlyRanks['max_rank'],
            'best_rank' => $bestRank,
            'best_rank_month' => $bestMonth,
        ];
    }

    /**
     * @param  array<string, mixed>  $compare
     * @return array<string, mixed>
     */
    protected function buildCutoffHistory(Store $store, array $compare): array
    {
        $primaryMonthly = $this->queryMonthlyCutoffs([$store->id]);
        $compareMonthly = $compare['type'] === 'store'
            ? $this->queryMonthlyCutoffs($compare['store_ids'])
            : Cache::remember(
                sprintf('analytics:bench-cutoffs:v2:%s:%s', $compare['key'], $compare['region'] ?? 'hk'),
                1800,
                fn (): array => $this->queryMonthlyCutoffs($compare['store_ids']),
            );

        $months = collect(array_keys($primaryMonthly))
            ->sort()
            ->values()
            ->all();

        $series = [
            [
                'name' => $store->name,
                'data' => array_map(fn (string $m): ?float => $primaryMonthly[$m] ?? null, $months),
            ],
            [
                'name' => $compare['label'],
                'data' => array_map(fn (string $m): ?float => $compareMonthly[$m] ?? null, $months),
            ],
        ];

        $earliestRow = StoreDailyStat::query()
            ->where('store_id', $store->id)
            ->where('peak_wait_group', '>', 0)
            ->whereNotNull('cutoff_minutes')
            ->where('cutoff_minutes', '>=', StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES)
            ->orderBy('cutoff_minutes')
            ->orderByDesc('stat_date')
            ->first(['stat_date', 'cutoff_minutes']);

        return [
            'labels' => $months,
            'series' => $series,
            'earliest_ever' => $earliestRow !== null ? [
                'formatted' => StoreAnalyticsService::formatMinutes($earliestRow->cutoff_minutes),
                'stat_date' => $earliestRow->stat_date->toDateString(),
            ] : null,
        ];
    }

    /**
     * @param  null|list<int>  $storeIds
     * @return array<string, float>
     */
    protected function queryMonthlyCutoffs(?array $storeIds): array
    {
        $query = StoreDailyStat::query()
            ->where('peak_wait_group', '>', 0)
            ->whereNotNull('cutoff_minutes')
            ->where('cutoff_minutes', '>=', StoreAnalyticsService::EVENING_CUTOFF_MIN_MINUTES);

        if ($storeIds !== null) {
            $query->whereIn('store_id', $storeIds);
        }

        return $query
            ->selectRaw("DATE_FORMAT(stat_date, '%Y-%m') as ym, ROUND(AVG(cutoff_minutes), 0) as avg_mins")
            ->groupBy('ym')
            ->orderBy('ym')
            ->pluck('avg_mins', 'ym')
            ->map(fn ($v): float => (float) $v)
            ->all();
    }

    protected function formatBucketLabel(string $bucket, string $granularity, CarbonImmutable $windowStart): string
    {
        if ($granularity === 'week') {
            return $windowStart->addDays(((int) $bucket) * 7)->format('y/m/d');
        }
        if ($granularity === 'month') {
            return $bucket;
        }

        return CarbonImmutable::parse($bucket)->format('m/d');
    }
}
