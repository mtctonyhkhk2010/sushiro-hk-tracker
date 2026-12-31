<?php

namespace App\Services;

use App\Models\Store;
use App\Models\StoreDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StoreAnalyticsService
{
    public const int EVENING_CUTOFF_MIN_MINUTES = 1020;

    public const int EARLY_CUTOFF_MAX_MINUTES = 1199;

    public const int CLOSING_HOUR = 22;

    /**
     * Weekday-aligned ranges (multiples of 7) so period comparisons match weekday/weekend counts.
     *
     * @var array<string, array{label: string, days: ?int}>
     */
    public const array RANGES = [
        '7d' => ['label' => '最近 7 日', 'days' => 7],
        '28d' => ['label' => '最近 4 週', 'days' => 28],
        '91d' => ['label' => '最近 13 週', 'days' => 91],
        '364d' => ['label' => '最近 52 週', 'days' => 364],
        'all' => ['label' => '全部歷史', 'days' => null],
    ];

    /**
     * Legacy range aliases mapped to weekday-aligned equivalents.
     *
     * @var array<string, string>
     */
    public const array LEGACY_RANGE_MAP = [
        '30d' => '28d',
        '90d' => '91d',
        '1y' => '364d',
    ];

    /**
     * @var array<string, string>
     */
    public const array DAY_TYPES = [
        'all' => '全部日子',
        'weekday' => '平日 (一至五)',
        'weekend' => '週末 (六、日)',
    ];

    /**
     * @var array<string, string>
     */
    public const array MEAL_PERIODS = [
        'all' => '全日',
        'lunch' => '午市 (11-14時)',
        'tea' => '下午茶 (15-17時)',
        'dinner' => '晚市 (18-21時)',
    ];

    /**
     * @var array<string, array{label: string, description: string}>
     */
    public const array LEADERBOARD_MODES = [
        'busiest' => ['label' => '最受歡迎', 'description' => '按平均輪候組數由高至低排序'],
        'fastest' => ['label' => '最快入座', 'description' => '按平均輪候時間由短至長排序'],
        'cutoff' => ['label' => '最早停飛', 'description' => '按晚市平均停飛時間由早至遲排序 (17:00 後，需達最低樣本數)'],
        'trending' => ['label' => '人氣升跌', 'description' => '按與上期比較的輪候組數升跌幅排序'],
        'efficiency' => ['label' => '翻枱效率', 'description' => '按每組平均輪候分鐘由低至高排序'],
    ];

    /**
     * @return list<string>
     */
    public function availableRegions(): array
    {
        return Cache::remember('analytics:regions', 3600, fn (): array => Store::query()
            ->select('region')
            ->distinct()
            ->orderBy('region')
            ->pluck('region')
            ->filter()
            ->values()
            ->all());
    }

    public function normalizeRange(string $range, string $default = '28d'): string
    {
        if (isset(self::LEGACY_RANGE_MAP[$range])) {
            $range = self::LEGACY_RANGE_MAP[$range];
        }

        return array_key_exists($range, self::RANGES) ? $range : $default;
    }

    public function normalizeRegion(string $region): string
    {
        if ($region === 'all') {
            return 'all';
        }

        return in_array($region, $this->availableRegions(), true) ? $region : 'all';
    }

    public function normalizeDayType(string $dayType): string
    {
        return array_key_exists($dayType, self::DAY_TYPES) ? $dayType : 'all';
    }

    public function normalizeMealPeriod(string $mealPeriod): string
    {
        return array_key_exists($mealPeriod, self::MEAL_PERIODS) ? $mealPeriod : 'all';
    }

    public function normalizeMode(string $mode): string
    {
        return array_key_exists($mode, self::LEADERBOARD_MODES) ? $mode : 'busiest';
    }

    /**
     * Build the full analytics payload for the overview dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDashboard(
        string $range = '28d',
        string $region = 'all',
        string $dayType = 'all',
        string $mealPeriod = 'all',
        bool $compare = true,
        string $trendMetric = 'wait_group',
        string $trendBreakdown = 'overall',
        string $mode = 'busiest',
    ): array {
        $range = $this->normalizeRange($range);
        $region = $this->normalizeRegion($region);
        $dayType = $this->normalizeDayType($dayType);
        $mealPeriod = $this->normalizeMealPeriod($mealPeriod);
        $trendMetric = in_array($trendMetric, ['wait_group', 'wait_time', 'cutoff'], true) ? $trendMetric : 'wait_group';
        $trendBreakdown = $region === 'all' && in_array($trendBreakdown, ['overall', 'region'], true) ? $trendBreakdown : 'overall';
        $mode = $this->normalizeMode($mode);

        $bounds = $this->resolveDataBounds();

        if ($bounds === null) {
            return [
                'has_data' => false,
                'meta' => [],
                'kpis' => [],
                'trend' => ['granularity' => 'day', 'metric' => $trendMetric, 'breakdown' => 'overall', 'labels' => [], 'series' => []],
                'leaderboard' => [],
                'hall_of_fame' => null,
            ];
        }

        $window = $this->resolveWindow($range, $bounds['earliest'], $bounds['latest'], $compare);

        $baseCacheKey = sprintf(
            'analytics:dashboard-base:v3:%s:%s:%s:%s:%d:%s',
            $bounds['latest']->toDateString(),
            $range,
            $region,
            $dayType,
            $window['compare'] ? 1 : 0,
            $mealPeriod,
        );

        $base = Cache::remember($baseCacheKey, 600, function () use (
            $bounds,
            $window,
            $region,
            $dayType,
            $mealPeriod,
        ): array {
            [$wgCol, $wtCol] = $this->mealColumns($mealPeriod);

            $stores = Store::query()
                ->when($region !== 'all', fn (Builder $query): Builder => $query->where('region', $region))
                ->get(['id', 'name', 'region'])
                ->keyBy('id');

            $storeIds = $stores->keys()->map(fn ($id): int => (int) $id)->all();

            $currentKpi = $this->aggregatePeriodSummary(
                $window['current_start'],
                $window['current_end'],
                $storeIds,
                $dayType,
                $wgCol,
                $wtCol,
            );

            $previousKpi = $window['compare'] && $window['previous_start'] !== null && $window['previous_end'] !== null
                ? $this->aggregatePeriodSummary(
                    $window['previous_start'],
                    $window['previous_end'],
                    $storeIds,
                    $dayType,
                    $wgCol,
                    $wtCol,
                )
                : null;

            $unsortedRows = $this->buildBaseLeaderboardRows(
                $stores,
                $window,
                $dayType,
                $wgCol,
                $wtCol,
            );

            $kpis = $this->formatKpis($currentKpi, $previousKpi, $unsortedRows);

            return [
                'meta' => [
                    'current_start' => $window['current_start']->toDateString(),
                    'current_end' => $window['current_end']->toDateString(),
                    'previous_start' => $window['compare'] ? $window['previous_start']?->toDateString() : null,
                    'previous_end' => $window['compare'] ? $window['previous_end']?->toDateString() : null,
                    'earliest_date' => $bounds['earliest']->toDateString(),
                    'latest_date' => $bounds['latest']->toDateString(),
                    'compare' => $window['compare'],
                    'granularity' => $window['granularity'],
                    'samples_in_range' => (int) ($currentKpi->total_samples ?? 0),
                    'store_count' => $stores->count(),
                    'meal_period' => $mealPeriod,
                    'min_cutoff_sample' => $window['window_days'] <= 7 ? 2 : 5,
                ],
                'kpis' => $kpis,
                'rows' => $unsortedRows,
                'store_ids' => $storeIds,
            ];
        });

        $leaderboard = $this->rankLeaderboardRows($base['rows'], $mode, $window['compare']);

        $trendCacheKey = sprintf(
            'analytics:dashboard-trend:v2:%s:%s:%s:%s:%d:%s:%s:%s',
            $bounds['latest']->toDateString(),
            $range,
            $region,
            $dayType,
            $window['compare'] ? 1 : 0,
            $mealPeriod,
            $trendMetric,
            $trendBreakdown,
        );

        $trend = Cache::remember($trendCacheKey, 600, function () use (
            $window,
            $region,
            $base,
            $dayType,
            $mealPeriod,
            $trendMetric,
            $trendBreakdown,
        ): array {
            [$wgCol, $wtCol] = $this->mealColumns($mealPeriod);

            return $this->buildTrend(
                $window,
                $region,
                $base['store_ids'],
                $dayType,
                $wgCol,
                $wtCol,
                $trendMetric,
                $trendBreakdown,
            );
        });

        return [
            'has_data' => true,
            'meta' => $base['meta'],
            'kpis' => $base['kpis'],
            'trend' => $trend,
            'leaderboard' => $leaderboard,
            'hall_of_fame' => $this->getHallOfFame(),
        ];
    }

    /**
     * Resolve earliest and latest completed active dates in store_daily_stats.
     * Excludes an in-progress today before closing hour (22:00) so partial-day data doesn't skew averages.
     *
     * @return null|array{earliest: CarbonImmutable, latest: CarbonImmutable}
     */
    public function resolveDataBounds(): ?array
    {
        $today = now()->toDateString();
        $excludeToday = now()->hour < self::CLOSING_HOUR;
        $cacheKey = 'analytics:data-bounds:v2:'.$today.':'.($excludeToday ? 'pre' : 'post');

        return Cache::remember($cacheKey, 300, function () use ($today, $excludeToday): ?array {
            $query = StoreDailyStat::query()->where('peak_wait_group', '>', 0);

            if ($excludeToday) {
                $query->where('stat_date', '!=', $today);
            }

            $activeRow = $query
                ->selectRaw('MIN(stat_date) as min_date, MAX(stat_date) as max_date')
                ->first();

            if ($activeRow !== null && $activeRow->min_date !== null && $activeRow->max_date !== null) {
                return [
                    'earliest' => CarbonImmutable::parse($activeRow->min_date)->startOfDay(),
                    'latest' => CarbonImmutable::parse($activeRow->max_date)->startOfDay(),
                ];
            }

            $fallbackRow = StoreDailyStat::query()
                ->where('peak_wait_group', '>', 0)
                ->selectRaw('MIN(stat_date) as min_date, MAX(stat_date) as max_date')
                ->first();

            if ($fallbackRow === null || $fallbackRow->min_date === null || $fallbackRow->max_date === null) {
                return null;
            }

            return [
                'earliest' => CarbonImmutable::parse($fallbackRow->min_date)->startOfDay(),
                'latest' => CarbonImmutable::parse($fallbackRow->max_date)->startOfDay(),
            ];
        });
    }

    /**
     * Shared window resolver so both overview leaderboard and branch analytics use identical date bounds.
     *
     * @return array{
     *     current_start: CarbonImmutable,
     *     current_end: CarbonImmutable,
     *     previous_start: ?CarbonImmutable,
     *     previous_end: ?CarbonImmutable,
     *     compare: bool,
     *     granularity: string,
     *     window_days: int
     * }
     */
    public function resolveWindow(
        string $range,
        CarbonImmutable $earliest,
        CarbonImmutable $latest,
        bool $compare,
    ): array {
        $range = $this->normalizeRange($range);
        $days = self::RANGES[$range]['days'];

        if ($days === null) {
            $totalDays = (int) $earliest->diffInDays($latest) + 1;

            return [
                'current_start' => $earliest,
                'current_end' => $latest,
                'previous_start' => null,
                'previous_end' => null,
                'compare' => false,
                'granularity' => 'month',
                'window_days' => $totalDays,
            ];
        }

        $currentEnd = $latest;
        $currentStart = $currentEnd->subDays($days - 1);
        if ($currentStart->lessThan($earliest)) {
            $currentStart = $earliest;
        }

        $actualDays = (int) $currentStart->diffInDays($currentEnd) + 1;
        $previousEnd = $currentStart->subDay();
        $previousStart = $previousEnd->subDays($actualDays - 1);

        $hasPrevious = $previousEnd->greaterThanOrEqualTo($earliest);
        $granularity = match (true) {
            $days <= 91 => 'day',
            $days <= 364 => 'week',
            default => 'month',
        };

        return [
            'current_start' => $currentStart,
            'current_end' => $currentEnd,
            'previous_start' => $hasPrevious ? $previousStart : null,
            'previous_end' => $hasPrevious ? $previousEnd : null,
            'compare' => $compare && $hasPrevious,
            'granularity' => $granularity,
            'window_days' => $actualDays,
        ];
    }

    /**
     * Shared period ranking across all active HK stores using identical rounding and tie-breakers.
     *
     * @return array{ranks: array<int, int>, total: int}
     */
    public function computePeriodRankings(
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $dayType = 'all',
        string $mealPeriod = 'all',
    ): array {
        $cacheKey = sprintf(
            'analytics:period-ranks:v2:%s:%s:%s:%s',
            $start->toDateString(),
            $end->toDateString(),
            $dayType,
            $mealPeriod,
        );

        return Cache::remember($cacheKey, 600, function () use ($start, $end, $dayType, $mealPeriod): array {
            [$wgCol, $wtCol] = $this->mealColumns($mealPeriod);
            $storeIds = Store::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $stats = $this->aggregateByStore($start, $end, $storeIds, $dayType, $wgCol, $wtCol);

            $entries = [];
            foreach ($stats as $storeId => $row) {
                $entries[] = [
                    'store_id' => (int) $storeId,
                    'avg_wait_group' => $row->avg_wait_group !== null ? round((float) $row->avg_wait_group, 1) : null,
                    'avg_wait_time' => $row->avg_wait_time !== null ? round((float) $row->avg_wait_time, 1) : null,
                ];
            }

            usort($entries, fn (array $a, array $b): int => $this->compareNullableDesc($a['avg_wait_group'], $b['avg_wait_group'])
                ?: $this->compareNullableDesc($a['avg_wait_time'], $b['avg_wait_time'])
                ?: $a['store_id'] <=> $b['store_id']);

            $ranks = [];
            foreach ($entries as $idx => $entry) {
                $ranks[$entry['store_id']] = $idx + 1;
            }

            return [
                'ranks' => $ranks,
                'total' => count($entries),
            ];
        });
    }

    /**
     * @return list<int>
     */
    public function availableHallOfFameYears(): array
    {
        return Cache::remember('analytics:hall-of-fame-years:v1', 3600, function (): array {
            $query = StoreDailyStat::query()->where('peak_wait_group', '>', 0);

            if (now()->hour < self::CLOSING_HOUR) {
                $query->where('stat_date', '!=', now()->toDateString());
            }

            return $query
                ->selectRaw('DISTINCT YEAR(stat_date) as stat_year')
                ->orderByDesc('stat_year')
                ->pluck('stat_year')
                ->map(fn ($year): int => (int) $year)
                ->values()
                ->all();
        });
    }

    public function normalizeHallOfFameYear(string $year): string
    {
        if ($year === 'all') {
            return 'all';
        }

        if (! ctype_digit($year)) {
            return 'all';
        }

        return in_array((int) $year, $this->availableHallOfFameYears(), true) ? $year : 'all';
    }

    /**
     * @return null|array<string, mixed>
     */
    public function getHallOfFame(string $year = 'all'): ?array
    {
        $year = $this->normalizeHallOfFameYear($year);
        $today = now()->toDateString();
        $excludeToday = now()->hour < self::CLOSING_HOUR;
        $cacheKey = sprintf('analytics:hall-of-fame:v3:%s:%s:%s', $year, $today, $excludeToday ? 'pre' : 'post');

        return Cache::remember($cacheKey, 3600, function () use ($year, $today, $excludeToday): ?array {
            $scoped = function () use ($year, $today, $excludeToday): Builder {
                $query = StoreDailyStat::query()->where('peak_wait_group', '>', 0);

                if ($excludeToday) {
                    $query->where('stat_date', '!=', $today);
                }

                if ($year !== 'all') {
                    $query->whereBetween('stat_date', ["{$year}-01-01", "{$year}-12-31"]);
                }

                return $query;
            };

            $totalSamples = (int) $scoped()->sum('sample_count');
            if ($totalSamples === 0) {
                return null;
            }

            $stores = Store::query()->get(['id', 'name', 'region'])->keyBy('id');

            $highestGroup = $scoped()
                ->orderByDesc('peak_wait_group')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'peak_wait_group', 'peak_hour']);

            $highestTime = $scoped()
                ->orderByDesc('peak_wait_time')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'peak_wait_time']);

            $earliestCutoff = $scoped()
                ->whereNotNull('cutoff_minutes')
                ->where('cutoff_minutes', '>=', self::EVENING_CUTOFF_MIN_MINUTES)
                ->orderBy('cutoff_minutes')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'cutoff_minutes']);

            $busiestDay = $scoped()
                ->selectRaw('stat_date, ROUND(AVG(avg_wait_group), 1) as hk_avg_wg, MAX(peak_wait_group) as max_wg')
                ->groupBy('stat_date')
                ->havingRaw('COUNT(*) >= 10')
                ->orderByDesc('hk_avg_wg')
                ->first();

            return [
                'year' => $year,
                'total_samples' => $totalSamples,
                'total_daily_rows' => $scoped()->count(),
                'highest_wait_group' => $highestGroup !== null ? [
                    'store_id' => $highestGroup->store_id,
                    'store_name' => $stores->get($highestGroup->store_id)?->name ?? '#'.$highestGroup->store_id,
                    'value' => (int) $highestGroup->peak_wait_group,
                    'stat_date' => $highestGroup->stat_date->toDateString(),
                    'peak_hour' => $highestGroup->peak_hour,
                ] : null,
                'highest_wait_time' => $highestTime !== null ? [
                    'store_id' => $highestTime->store_id,
                    'store_name' => $stores->get($highestTime->store_id)?->name ?? '#'.$highestTime->store_id,
                    'value' => (int) $highestTime->peak_wait_time,
                    'stat_date' => $highestTime->stat_date->toDateString(),
                ] : null,
                'earliest_cutoff' => $earliestCutoff !== null ? [
                    'store_id' => $earliestCutoff->store_id,
                    'store_name' => $stores->get($earliestCutoff->store_id)?->name ?? '#'.$earliestCutoff->store_id,
                    'cutoff_formatted' => self::formatMinutes($earliestCutoff->cutoff_minutes),
                    'stat_date' => $earliestCutoff->stat_date->toDateString(),
                ] : null,
                'busiest_day' => $busiestDay !== null ? [
                    'stat_date' => CarbonImmutable::parse($busiestDay->stat_date)->toDateString(),
                    'avg_wait_group' => (float) $busiestDay->hk_avg_wg,
                    'peak_wait_group' => (int) $busiestDay->max_wg,
                ] : null,
            ];
        });
    }

    public static function formatMinutes(?float $minutes): ?string
    {
        if ($minutes === null) {
            return null;
        }

        $rounded = (int) round($minutes);
        $hours = intdiv($rounded, 60);
        $mins = $rounded % 60;

        return sprintf('%02d:%02d', $hours, $mins);
    }

    public static function percentDelta(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous <= 0.0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function mealColumns(string $mealPeriod): array
    {
        return match ($mealPeriod) {
            'lunch' => ['lunch_avg_wait_group', 'lunch_avg_wait_time'],
            'tea' => ['tea_avg_wait_group', 'tea_avg_wait_time'],
            'dinner' => ['dinner_avg_wait_group', 'dinner_avg_wait_time'],
            default => ['avg_wait_group', 'avg_wait_time'],
        };
    }

    /**
     * @param  list<int>  $storeIds
     */
    protected function baseQuery(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $storeIds,
        string $dayType,
    ): Builder {
        $query = StoreDailyStat::query()
            ->where('peak_wait_group', '>', 0)
            ->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()]);

        if ($storeIds !== []) {
            $query->whereIn('store_id', $storeIds);
        } else {
            $query->whereRaw('1 = 0');
        }

        if ($dayType === 'weekday') {
            $query->whereIn('day_of_week', [1, 2, 3, 4, 5]);
        } elseif ($dayType === 'weekend') {
            $query->whereIn('day_of_week', [0, 6]);
        }

        return $query;
    }

    /**
     * @param  list<int>  $storeIds
     */
    protected function aggregatePeriodSummary(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $storeIds,
        string $dayType,
        string $wgCol,
        string $wtCol,
    ): ?object {
        return $this->baseQuery($start, $end, $storeIds, $dayType)
            ->selectRaw("
                AVG({$wgCol}) as avg_wait_group,
                MAX(peak_wait_group) as peak_wait_group,
                AVG({$wtCol}) as avg_wait_time,
                AVG(quick_wait_rate) as quick_wait_rate,
                AVG(CASE WHEN cutoff_minutes >= ? THEN cutoff_minutes ELSE NULL END) as avg_cutoff_minutes,
                SUM(CASE WHEN cutoff_minutes BETWEEN ? AND ? THEN 1 ELSE 0 END) as early_cutoff_days,
                SUM(CASE WHEN cutoff_minutes >= ? THEN 1 ELSE 0 END) as evening_cutoff_days,
                SUM(CASE WHEN cutoff_minutes IS NULL OR cutoff_minutes >= ? THEN 1 ELSE 0 END) as known_evening_days,
                COUNT(*) as store_days,
                SUM(sample_count) as total_samples
            ", [
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EARLY_CUTOFF_MAX_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
            ])
            ->first();
    }

    /**
     * @param  Collection<int, Store>  $stores
     * @param  array<string, mixed>  $window
     * @return list<array<string, mixed>>
     */
    protected function buildBaseLeaderboardRows(
        Collection $stores,
        array $window,
        string $dayType,
        string $wgCol,
        string $wtCol,
    ): array {
        $storeIds = $stores->keys()->map(fn ($id): int => (int) $id)->all();
        if ($storeIds === []) {
            return [];
        }

        $currentStats = $this->aggregateByStore(
            $window['current_start'],
            $window['current_end'],
            $storeIds,
            $dayType,
            $wgCol,
            $wtCol,
        );

        $previousStats = $window['compare'] && $window['previous_start'] !== null && $window['previous_end'] !== null
            ? $this->aggregateByStore(
                $window['previous_start'],
                $window['previous_end'],
                $storeIds,
                $dayType,
                $wgCol,
                $wtCol,
            )
            : collect();

        $sparklines = $this->buildSparklines(
            $window['current_start'],
            $window['current_end'],
            $storeIds,
            $dayType,
            $wgCol,
        );

        $minCutoffSample = $window['window_days'] <= 7 ? 2 : 5;
        $rows = [];

        foreach ($currentStats as $storeId => $stat) {
            $store = $stores->get((int) $storeId);
            if ($store === null) {
                continue;
            }

            $prev = $window['compare'] ? $previousStats->get($storeId) : null;
            $avgWg = $stat->avg_wait_group !== null ? round((float) $stat->avg_wait_group, 1) : null;
            $prevAvgWg = $prev?->avg_wait_group !== null ? round((float) $prev->avg_wait_group, 1) : null;
            $avgWt = $stat->avg_wait_time !== null ? round((float) $stat->avg_wait_time, 1) : null;
            $prevAvgWt = $prev?->avg_wait_time !== null ? round((float) $prev->avg_wait_time, 1) : null;
            $avgCutoff = $stat->avg_cutoff_minutes !== null ? round((float) $stat->avg_cutoff_minutes, 1) : null;
            $prevAvgCutoff = $prev?->avg_cutoff_minutes !== null ? round((float) $prev->avg_cutoff_minutes, 1) : null;

            $daysTracked = (int) $stat->days_tracked;
            $eveningCutoffDays = (int) $stat->evening_cutoff_days;
            $earlyCutoffDays = (int) $stat->early_cutoff_days;
            $knownEveningDays = (int) $stat->known_evening_days;

            $cutoffFreqRate = $knownEveningDays > 0 ? round(($eveningCutoffDays / $knownEveningDays) * 100, 1) : null;
            $earlyCutoffRate = $knownEveningDays > 0 ? round(($earlyCutoffDays / $knownEveningDays) * 100, 1) : null;
            $cutoffLowSample = $avgCutoff !== null && ($eveningCutoffDays < $minCutoffSample || ($cutoffFreqRate !== null && $cutoffFreqRate < 10.0));

            $minsPerGroup = ($avgWg !== null && $avgWg >= 1.0 && $avgWt !== null) ? round($avgWt / $avgWg, 2) : null;
            $prevMinsPerGroup = ($prevAvgWg !== null && $prevAvgWg >= 1.0 && $prevAvgWt !== null)
                ? round($prevAvgWt / $prevAvgWg, 2)
                : null;

            $rows[] = [
                'store_id' => (int) $storeId,
                'name' => $store->name,
                'region' => $store->region,
                'days_tracked' => $daysTracked,
                'avg_wait_group' => $avgWg,
                'prev_avg_wait_group' => $prevAvgWg,
                'wait_group_delta_pct' => $window['compare'] ? self::percentDelta($avgWg, $prevAvgWg) : null,
                'peak_wait_group' => (int) $stat->peak_wait_group,
                'avg_wait_time' => $avgWt,
                'prev_avg_wait_time' => $prevAvgWt,
                'wait_time_delta_pct' => $window['compare'] ? self::percentDelta($avgWt, $prevAvgWt) : null,
                'quick_wait_rate' => $stat->quick_wait_rate !== null ? round((float) $stat->quick_wait_rate, 1) : null,
                'avg_cutoff_minutes' => $avgCutoff,
                'prev_avg_cutoff_minutes' => $prevAvgCutoff,
                'avg_cutoff_formatted' => self::formatMinutes($avgCutoff),
                'cutoff_delta_minutes' => ($window['compare'] && $avgCutoff !== null && $prevAvgCutoff !== null)
                    ? (int) round($avgCutoff - $prevAvgCutoff)
                    : null,
                'evening_cutoff_days' => $eveningCutoffDays,
                'known_evening_days' => $knownEveningDays,
                'early_cutoff_rate' => $earlyCutoffRate,
                'cutoff_frequency_rate' => $cutoffFreqRate,
                'cutoff_low_sample' => $cutoffLowSample,
                'mins_per_group' => $minsPerGroup,
                'prev_mins_per_group' => $prevMinsPerGroup,
                'sparkline' => $sparklines[$storeId] ?? [],
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function rankLeaderboardRows(array $rows, string $mode, bool $compare): array
    {
        $previousRanks = $compare ? $this->computePreviousRanks($rows, $mode) : [];

        usort($rows, fn (array $a, array $b): int => $this->compareLeaderboardRows($a, $b, $mode));

        foreach ($rows as $index => &$row) {
            $rank = $index + 1;
            $prevRank = $previousRanks[$row['store_id']] ?? null;
            $row['rank'] = $rank;
            $row['previous_rank'] = $prevRank;
            $row['rank_change'] = ($compare && $prevRank !== null) ? ($prevRank - $rank) : null;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param  list<int>  $storeIds
     * @return Collection<int, object>
     */
    protected function aggregateByStore(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $storeIds,
        string $dayType,
        string $wgCol,
        string $wtCol,
    ): Collection {
        return $this->baseQuery($start, $end, $storeIds, $dayType)
            ->selectRaw("
                store_id,
                COUNT(*) as days_tracked,
                AVG({$wgCol}) as avg_wait_group,
                MAX(peak_wait_group) as peak_wait_group,
                AVG({$wtCol}) as avg_wait_time,
                AVG(quick_wait_rate) as quick_wait_rate,
                AVG(CASE WHEN cutoff_minutes >= ? THEN cutoff_minutes ELSE NULL END) as avg_cutoff_minutes,
                SUM(CASE WHEN cutoff_minutes >= ? THEN 1 ELSE 0 END) as evening_cutoff_days,
                SUM(CASE WHEN cutoff_minutes BETWEEN ? AND ? THEN 1 ELSE 0 END) as early_cutoff_days,
                SUM(CASE WHEN cutoff_minutes IS NULL OR cutoff_minutes >= ? THEN 1 ELSE 0 END) as known_evening_days
            ", [
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EARLY_CUTOFF_MAX_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
            ])
            ->groupBy('store_id')
            ->get()
            ->keyBy('store_id');
    }

    /**
     * @param  list<int>  $storeIds
     * @return array<int, list<float>>
     */
    protected function buildSparklines(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $storeIds,
        string $dayType,
        string $wgCol,
    ): array {
        $rows = $this->baseQuery($start, $end, $storeIds, $dayType)
            ->orderBy('stat_date')
            ->get(['store_id', 'stat_date', DB::raw("{$wgCol} as metric_value")]);

        $grouped = [];
        foreach ($rows as $row) {
            if ($row->metric_value === null) {
                continue;
            }
            $grouped[(int) $row->store_id][] = (float) $row->metric_value;
        }

        $maxPoints = 14;
        $sparklines = [];

        foreach ($grouped as $storeId => $values) {
            $count = count($values);
            if ($count <= $maxPoints) {
                $sparklines[$storeId] = array_map(fn (float $v): float => round($v, 1), $values);

                continue;
            }

            $bucketed = [];
            $bucketSize = $count / $maxPoints;
            for ($i = 0; $i < $maxPoints; $i++) {
                $sliceStart = (int) floor($i * $bucketSize);
                $sliceEnd = (int) floor(($i + 1) * $bucketSize);
                $slice = array_slice($values, $sliceStart, max(1, $sliceEnd - $sliceStart));
                $bucketed[] = round(array_sum($slice) / count($slice), 1);
            }
            $sparklines[$storeId] = $bucketed;
        }

        return $sparklines;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, int>
     */
    protected function computePreviousRanks(array $rows, string $mode): array
    {
        if ($mode === 'trending') {
            return [];
        }

        $eligible = array_values(array_filter($rows, function (array $row) use ($mode): bool {
            return match ($mode) {
                'busiest' => $row['prev_avg_wait_group'] !== null,
                'fastest' => $row['prev_avg_wait_time'] !== null,
                'cutoff' => $row['prev_avg_cutoff_minutes'] !== null && ! $row['cutoff_low_sample'],
                'efficiency' => $row['prev_mins_per_group'] !== null,
                default => false,
            };
        }));

        usort($eligible, function (array $a, array $b) use ($mode): int {
            return match ($mode) {
                'busiest' => $b['prev_avg_wait_group'] <=> $a['prev_avg_wait_group']
                    ?: $this->compareNullableDesc($a['prev_avg_wait_time'], $b['prev_avg_wait_time'])
                    ?: $a['store_id'] <=> $b['store_id'],
                'fastest' => $a['prev_avg_wait_time'] <=> $b['prev_avg_wait_time']
                    ?: $a['store_id'] <=> $b['store_id'],
                'cutoff' => $a['prev_avg_cutoff_minutes'] <=> $b['prev_avg_cutoff_minutes']
                    ?: $a['store_id'] <=> $b['store_id'],
                'efficiency' => $a['prev_mins_per_group'] <=> $b['prev_mins_per_group']
                    ?: $a['store_id'] <=> $b['store_id'],
                default => 0,
            };
        });

        $ranks = [];
        foreach ($eligible as $index => $row) {
            $ranks[$row['store_id']] = $index + 1;
        }

        return $ranks;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    protected function compareLeaderboardRows(array $a, array $b, string $mode): int
    {
        return match ($mode) {
            'fastest' => $this->compareNullableAsc($a['avg_wait_time'], $b['avg_wait_time'])
                ?: $this->compareNullableDesc($a['quick_wait_rate'], $b['quick_wait_rate'])
                ?: $a['store_id'] <=> $b['store_id'],
            'cutoff' => $this->compareCutoffRows($a, $b),
            'trending' => $this->compareNullableDesc($a['wait_group_delta_pct'], $b['wait_group_delta_pct'])
                ?: $this->compareNullableDesc($a['avg_wait_group'], $b['avg_wait_group'])
                ?: $a['store_id'] <=> $b['store_id'],
            'efficiency' => $this->compareNullableAsc($a['mins_per_group'], $b['mins_per_group'])
                ?: $this->compareNullableDesc($a['avg_wait_group'], $b['avg_wait_group'])
                ?: $a['store_id'] <=> $b['store_id'],
            default => $this->compareNullableDesc($a['avg_wait_group'], $b['avg_wait_group'])
                ?: $this->compareNullableDesc($a['avg_wait_time'], $b['avg_wait_time'])
                ?: $a['store_id'] <=> $b['store_id'],
        };
    }

    /**
     * Qualified cutoff stores rank first by earliest cutoff time; low-sample stores rank after; null cutoffs last.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    protected function compareCutoffRows(array $a, array $b): int
    {
        $tierA = $a['avg_cutoff_minutes'] === null ? 2 : ($a['cutoff_low_sample'] ? 1 : 0);
        $tierB = $b['avg_cutoff_minutes'] === null ? 2 : ($b['cutoff_low_sample'] ? 1 : 0);

        if ($tierA !== $tierB) {
            return $tierA <=> $tierB;
        }

        return $this->compareNullableAsc($a['avg_cutoff_minutes'], $b['avg_cutoff_minutes'])
            ?: $b['evening_cutoff_days'] <=> $a['evening_cutoff_days']
            ?: $a['store_id'] <=> $b['store_id'];
    }

    protected function compareNullableAsc(?float $a, ?float $b): int
    {
        if ($a === null && $b === null) {
            return 0;
        }
        if ($a === null) {
            return 1;
        }
        if ($b === null) {
            return -1;
        }

        return $a <=> $b;
    }

    protected function compareNullableDesc(?float $a, ?float $b): int
    {
        if ($a === null && $b === null) {
            return 0;
        }
        if ($a === null) {
            return 1;
        }
        if ($b === null) {
            return -1;
        }

        return $b <=> $a;
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  list<int>  $storeIds
     * @return array{granularity: string, metric: string, breakdown: string, labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildTrend(
        array $window,
        string $region,
        array $storeIds,
        string $dayType,
        string $wgCol,
        string $wtCol,
        string $trendMetric,
        string $trendBreakdown,
    ): array {
        $granularity = $window['granularity'];
        $metricExpr = match ($trendMetric) {
            'wait_time' => "ROUND(AVG({$wtCol}), 1)",
            'cutoff' => 'ROUND(AVG(CASE WHEN cutoff_minutes >= '.self::EVENING_CUTOFF_MIN_MINUTES.' THEN cutoff_minutes ELSE NULL END), 0)',
            default => "ROUND(AVG({$wgCol}), 1)",
        };

        if ($trendBreakdown === 'region' && $region === 'all') {
            return $this->buildRegionalTrend($window, $dayType, $metricExpr, $trendMetric);
        }

        if ($granularity === 'day') {
            return $this->buildDailyAlignedTrend($window, $storeIds, $dayType, $metricExpr, $trendMetric);
        }

        if ($granularity === 'week') {
            return $this->buildWeeklyAlignedTrend($window, $storeIds, $dayType, $metricExpr, $trendMetric);
        }

        $currentPoints = $this->baseQuery($window['current_start'], $window['current_end'], $storeIds, $dayType)
            ->selectRaw("DATE_FORMAT(stat_date, '%Y-%m') as bucket, {$metricExpr} as metric_value")
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        $labels = [];
        $currentData = [];
        foreach ($currentPoints as $point) {
            $labels[] = (string) $point->bucket;
            $currentData[] = $point->metric_value !== null ? (float) $point->metric_value : null;
        }

        return [
            'granularity' => 'month',
            'metric' => $trendMetric,
            'breakdown' => 'overall',
            'labels' => $labels,
            'series' => [
                ['name' => '今期', 'data' => $currentData],
            ],
        ];
    }

    /**
     * Align daily trend points strictly by date offset so missing days never shift the previous-period line.
     *
     * @param  array<string, mixed>  $window
     * @param  list<int>  $storeIds
     * @return array{granularity: string, metric: string, breakdown: string, labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildDailyAlignedTrend(
        array $window,
        array $storeIds,
        string $dayType,
        string $metricExpr,
        string $trendMetric,
    ): array {
        $currentRows = $this->baseQuery($window['current_start'], $window['current_end'], $storeIds, $dayType)
            ->selectRaw("stat_date, {$metricExpr} as metric_value")
            ->groupBy('stat_date')
            ->pluck('metric_value', 'stat_date')
            ->all();

        $previousRows = ($window['compare'] && $window['previous_start'] !== null && $window['previous_end'] !== null)
            ? $this->baseQuery($window['previous_start'], $window['previous_end'], $storeIds, $dayType)
                ->selectRaw("stat_date, {$metricExpr} as metric_value")
                ->groupBy('stat_date')
                ->pluck('metric_value', 'stat_date')
                ->all()
            : [];

        $offsetDays = (int) $window['window_days'];
        $labels = [];
        $currentData = [];
        $previousData = [];

        $cursor = $window['current_start'];
        while ($cursor->lessThanOrEqualTo($window['current_end'])) {
            $dow = $cursor->dayOfWeek;
            $matchesDayType = match ($dayType) {
                'weekday' => $dow >= 1 && $dow <= 5,
                'weekend' => $dow === 0 || $dow === 6,
                default => true,
            };

            if ($matchesDayType) {
                $curKey = $cursor->toDateString();
                $prevKey = $cursor->subDays($offsetDays)->toDateString();

                $labels[] = $cursor->format('m/d');
                $currentData[] = isset($currentRows[$curKey]) && $currentRows[$curKey] !== null ? (float) $currentRows[$curKey] : null;
                $previousData[] = isset($previousRows[$prevKey]) && $previousRows[$prevKey] !== null ? (float) $previousRows[$prevKey] : null;
            }

            $cursor = $cursor->addDay();
        }

        $series = [
            ['name' => '今期', 'data' => $currentData],
        ];

        if ($window['compare']) {
            $series[] = ['name' => '上期對比', 'data' => $previousData];
        }

        return [
            'granularity' => 'day',
            'metric' => $trendMetric,
            'breakdown' => 'overall',
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * Bucket weekly trends into exact 7-day blocks starting from current_start (zero partial first week).
     *
     * @param  array<string, mixed>  $window
     * @param  list<int>  $storeIds
     * @return array{granularity: string, metric: string, breakdown: string, labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildWeeklyAlignedTrend(
        array $window,
        array $storeIds,
        string $dayType,
        string $metricExpr,
        string $trendMetric,
    ): array {
        $startStr = $window['current_start']->toDateString();
        $currentRows = $this->baseQuery($window['current_start'], $window['current_end'], $storeIds, $dayType)
            ->selectRaw("FLOOR(DATEDIFF(stat_date, ?) / 7) as week_idx, {$metricExpr} as metric_value", [$startStr])
            ->groupBy('week_idx')
            ->pluck('metric_value', 'week_idx')
            ->all();

        $previousRows = [];
        if ($window['compare'] && $window['previous_start'] !== null && $window['previous_end'] !== null) {
            $prevStartStr = $window['previous_start']->toDateString();
            $previousRows = $this->baseQuery($window['previous_start'], $window['previous_end'], $storeIds, $dayType)
                ->selectRaw("FLOOR(DATEDIFF(stat_date, ?) / 7) as week_idx, {$metricExpr} as metric_value", [$prevStartStr])
                ->groupBy('week_idx')
                ->pluck('metric_value', 'week_idx')
                ->all();
        }

        $totalWeeks = (int) ceil($window['window_days'] / 7);
        $labels = [];
        $currentData = [];
        $previousData = [];

        for ($w = 0; $w < $totalWeeks; $w++) {
            $weekStart = $window['current_start']->addDays($w * 7);
            $labels[] = $weekStart->format('y/m/d');
            $currentData[] = isset($currentRows[$w]) && $currentRows[$w] !== null ? (float) $currentRows[$w] : null;
            $previousData[] = isset($previousRows[$w]) && $previousRows[$w] !== null ? (float) $previousRows[$w] : null;
        }

        $series = [
            ['name' => '今期', 'data' => $currentData],
        ];

        if ($window['compare']) {
            $series[] = ['name' => '上期對比', 'data' => $previousData];
        }

        return [
            'granularity' => 'week',
            'metric' => $trendMetric,
            'breakdown' => 'overall',
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array{granularity: string, metric: string, breakdown: string, labels: list<string>, series: list<array<string, mixed>>}
     */
    protected function buildRegionalTrend(
        array $window,
        string $dayType,
        string $metricExpr,
        string $trendMetric,
    ): array {
        $granularity = $window['granularity'];
        $startStr = $window['current_start']->toDateString();

        $query = StoreDailyStat::query()
            ->join('stores', 'stores.id', '=', 'store_daily_stats.store_id')
            ->where('store_daily_stats.peak_wait_group', '>', 0)
            ->whereBetween('store_daily_stats.stat_date', [
                $startStr,
                $window['current_end']->toDateString(),
            ]);

        if ($dayType === 'weekday') {
            $query->whereIn('store_daily_stats.day_of_week', [1, 2, 3, 4, 5]);
        } elseif ($dayType === 'weekend') {
            $query->whereIn('store_daily_stats.day_of_week', [0, 6]);
        }

        if ($granularity === 'week') {
            $rows = $query
                ->selectRaw("stores.region, FLOOR(DATEDIFF(store_daily_stats.stat_date, ?) / 7) as bucket, {$metricExpr} as metric_value", [$startStr])
                ->groupBy('stores.region', 'bucket')
                ->orderBy('bucket')
                ->get();
        } else {
            $bucketExpr = $granularity === 'month'
                ? "DATE_FORMAT(store_daily_stats.stat_date, '%Y-%m')"
                : 'store_daily_stats.stat_date';

            $rows = $query
                ->selectRaw("stores.region, {$bucketExpr} as bucket, {$metricExpr} as metric_value")
                ->groupBy('stores.region', 'bucket')
                ->orderBy('bucket')
                ->get();
        }

        $buckets = $rows->pluck('bucket')->unique()->sort()->values()->all();
        $regions = $this->availableRegions();

        $lookup = [];
        foreach ($rows as $row) {
            $lookup[$row->region][(string) $row->bucket] = $row->metric_value !== null ? (float) $row->metric_value : null;
        }

        $series = [];
        foreach ($regions as $reg) {
            $data = [];
            foreach ($buckets as $bucket) {
                $data[] = $lookup[$reg][(string) $bucket] ?? null;
            }
            $series[] = [
                'name' => $reg,
                'data' => $data,
            ];
        }

        $labels = array_map(function ($bucket) use ($granularity, $window): string {
            if ($granularity === 'week') {
                return $window['current_start']->addDays(((int) $bucket) * 7)->format('y/m/d');
            }
            if ($granularity === 'month') {
                return (string) $bucket;
            }

            return CarbonImmutable::parse((string) $bucket)->format('m/d');
        }, $buckets);

        return [
            'granularity' => $granularity,
            'metric' => $trendMetric,
            'breakdown' => 'region',
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $leaderboard
     * @return array<string, mixed>
     */
    protected function formatKpis(?object $current, ?object $previous, array $leaderboard): array
    {
        $avgWg = $current?->avg_wait_group !== null ? round((float) $current->avg_wait_group, 1) : 0.0;
        $prevAvgWg = $previous?->avg_wait_group !== null ? round((float) $previous->avg_wait_group, 1) : null;

        $avgWt = $current?->avg_wait_time !== null ? round((float) $current->avg_wait_time, 1) : 0.0;
        $prevAvgWt = $previous?->avg_wait_time !== null ? round((float) $previous->avg_wait_time, 1) : null;

        $avgCutoff = $current?->avg_cutoff_minutes !== null ? round((float) $current->avg_cutoff_minutes, 1) : null;
        $prevAvgCutoff = $previous?->avg_cutoff_minutes !== null ? round((float) $previous->avg_cutoff_minutes, 1) : null;

        $knownEveningDays = (int) ($current?->known_evening_days ?? 0);
        $earlyCutoffRate = $knownEveningDays > 0
            ? round(((int) ($current?->early_cutoff_days ?? 0) / $knownEveningDays) * 100, 1)
            : null;

        $busiest = collect($leaderboard)
            ->filter(fn (array $row): bool => $row['avg_wait_group'] !== null)
            ->sortByDesc('avg_wait_group')
            ->first();
        $easiest = collect($leaderboard)
            ->filter(fn (array $row): bool => $row['avg_wait_time'] !== null)
            ->sortBy('avg_wait_time')
            ->first();
        $rising = collect($leaderboard)
            ->filter(fn (array $row): bool => $row['wait_group_delta_pct'] !== null && $row['days_tracked'] >= 3)
            ->sortByDesc('wait_group_delta_pct')
            ->first();

        return [
            'avg_wait_group' => [
                'value' => $avgWg,
                'previous' => $prevAvgWg,
                'delta_pct' => self::percentDelta($avgWg, $prevAvgWg),
                'peak_value' => (int) ($current?->peak_wait_group ?? 0),
            ],
            'avg_wait_time' => [
                'value' => $avgWt,
                'previous' => $prevAvgWt,
                'delta_pct' => self::percentDelta($avgWt, $prevAvgWt),
                'quick_wait_rate' => $current?->quick_wait_rate !== null ? round((float) $current->quick_wait_rate, 1) : null,
            ],
            'avg_cutoff' => [
                'formatted' => self::formatMinutes($avgCutoff),
                'minutes' => $avgCutoff,
                'previous_formatted' => self::formatMinutes($prevAvgCutoff),
                'delta_minutes' => ($avgCutoff !== null && $prevAvgCutoff !== null)
                    ? (int) round($avgCutoff - $prevAvgCutoff)
                    : null,
                'early_cutoff_rate' => $earlyCutoffRate,
            ],
            'highlights' => [
                'busiest' => $busiest !== null ? [
                    'store_id' => $busiest['store_id'],
                    'name' => $busiest['name'],
                    'region' => $busiest['region'],
                    'avg_wait_group' => $busiest['avg_wait_group'],
                ] : null,
                'easiest' => $easiest !== null ? [
                    'store_id' => $easiest['store_id'],
                    'name' => $easiest['name'],
                    'region' => $easiest['region'],
                    'avg_wait_time' => $easiest['avg_wait_time'],
                ] : null,
                'rising' => $rising !== null ? [
                    'store_id' => $rising['store_id'],
                    'name' => $rising['name'],
                    'region' => $rising['region'],
                    'delta_pct' => $rising['wait_group_delta_pct'],
                ] : null,
            ],
        ];
    }
}
