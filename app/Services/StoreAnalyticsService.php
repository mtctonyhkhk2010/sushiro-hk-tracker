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

    /**
     * @var array<string, array{label: string, days: ?int}>
     */
    public const array RANGES = [
        '7d' => ['label' => '最近 7 日', 'days' => 7],
        '30d' => ['label' => '最近 30 日', 'days' => 30],
        '90d' => ['label' => '最近 90 日', 'days' => 90],
        '1y' => ['label' => '最近 1 年', 'days' => 365],
        'all' => ['label' => '全部歷史', 'days' => null],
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
        'cutoff' => ['label' => '最早停飛', 'description' => '按晚市平均停飛時間由早至遲排序 (17:00 後)'],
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

    /**
     * Build the full analytics payload for the dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDashboard(
        string $range = '30d',
        string $region = 'all',
        string $dayType = 'all',
        string $mealPeriod = 'all',
        bool $compare = true,
        string $trendMetric = 'wait_group',
        string $trendBreakdown = 'overall',
        string $mode = 'busiest',
    ): array {
        $range = array_key_exists($range, self::RANGES) ? $range : '30d';
        $dayType = array_key_exists($dayType, self::DAY_TYPES) ? $dayType : 'all';
        $mealPeriod = array_key_exists($mealPeriod, self::MEAL_PERIODS) ? $mealPeriod : 'all';
        $trendMetric = in_array($trendMetric, ['wait_group', 'wait_time', 'cutoff'], true) ? $trendMetric : 'wait_group';
        $trendBreakdown = in_array($trendBreakdown, ['overall', 'region'], true) ? $trendBreakdown : 'overall';
        $mode = array_key_exists($mode, self::LEADERBOARD_MODES) ? $mode : 'busiest';

        $bounds = $this->resolveDataBounds();

        if ($bounds === null) {
            return [
                'has_data' => false,
                'meta' => [],
                'kpis' => [],
                'trend' => ['granularity' => 'day', 'labels' => [], 'series' => []],
                'leaderboard' => [],
                'hall_of_fame' => null,
            ];
        }

        $window = $this->resolveWindow($range, $bounds['earliest'], $bounds['latest'], $compare);
        $cacheKey = sprintf(
            'analytics:dashboard:v1:%s:%s:%s:%s:%d:%s:%s:%s:%s',
            $bounds['latest']->toDateString(),
            $range,
            $region,
            $dayType,
            $window['compare'] ? 1 : 0,
            $mealPeriod,
            $trendMetric,
            $trendBreakdown,
            $mode,
        );

        return Cache::remember($cacheKey, 600, function () use (
            $bounds,
            $window,
            $region,
            $dayType,
            $mealPeriod,
            $trendMetric,
            $trendBreakdown,
            $mode,
        ): array {
            [$wgCol, $wtCol] = $this->mealColumns($mealPeriod);

            $stores = Store::query()
                ->when($region !== 'all', fn (Builder $query): Builder => $query->where('region', $region))
                ->get(['id', 'name', 'region'])
                ->keyBy('id');

            $storeIds = $stores->keys()->all();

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

            $leaderboard = $this->buildLeaderboard(
                $stores,
                $window,
                $dayType,
                $wgCol,
                $wtCol,
                $mode,
            );

            $trend = $this->buildTrend(
                $window,
                $region,
                $storeIds,
                $dayType,
                $wgCol,
                $wtCol,
                $trendMetric,
                $trendBreakdown,
            );

            $kpis = $this->formatKpis($currentKpi, $previousKpi, $leaderboard);

            return [
                'has_data' => true,
                'meta' => [
                    'current_start' => $window['current_start']->toDateString(),
                    'current_end' => $window['current_end']->toDateString(),
                    'previous_start' => $window['previous_start']?->toDateString(),
                    'previous_end' => $window['previous_end']?->toDateString(),
                    'earliest_date' => $bounds['earliest']->toDateString(),
                    'latest_date' => $bounds['latest']->toDateString(),
                    'compare' => $window['compare'],
                    'granularity' => $window['granularity'],
                    'samples_in_range' => (int) ($currentKpi->total_samples ?? 0),
                    'store_count' => $stores->count(),
                ],
                'kpis' => $kpis,
                'trend' => $trend,
                'leaderboard' => $leaderboard,
                'hall_of_fame' => $this->getHallOfFame(),
            ];
        });
    }

    /**
     * @return null|array{earliest: CarbonImmutable, latest: CarbonImmutable}
     */
    public function resolveDataBounds(): ?array
    {
        return Cache::remember('analytics:data-bounds', 300, function (): ?array {
            $activeRow = StoreDailyStat::query()
                ->where('peak_wait_group', '>', 0)
                ->selectRaw('MIN(stat_date) as min_date, MAX(stat_date) as max_date')
                ->first();

            if ($activeRow !== null && $activeRow->min_date !== null && $activeRow->max_date !== null) {
                return [
                    'earliest' => CarbonImmutable::parse($activeRow->min_date)->startOfDay(),
                    'latest' => CarbonImmutable::parse($activeRow->max_date)->startOfDay(),
                ];
            }

            $row = StoreDailyStat::query()
                ->selectRaw('MIN(stat_date) as min_date, MAX(stat_date) as max_date')
                ->first();

            if ($row === null || $row->min_date === null || $row->max_date === null) {
                return null;
            }

            return [
                'earliest' => CarbonImmutable::parse($row->min_date)->startOfDay(),
                'latest' => CarbonImmutable::parse($row->max_date)->startOfDay(),
            ];
        });
    }

    /**
     * @return null|array<string, mixed>
     */
    public function getHallOfFame(): ?array
    {
        return Cache::remember('analytics:hall-of-fame', 3600, function (): ?array {
            $totalSamples = (int) StoreDailyStat::query()->sum('sample_count');
            if ($totalSamples === 0) {
                return null;
            }

            $stores = Store::query()->get(['id', 'name', 'region'])->keyBy('id');

            $highestGroup = StoreDailyStat::query()
                ->orderByDesc('peak_wait_group')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'peak_wait_group', 'peak_hour']);

            $highestTime = StoreDailyStat::query()
                ->orderByDesc('peak_wait_time')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'peak_wait_time']);

            $earliestCutoff = StoreDailyStat::query()
                ->whereNotNull('cutoff_minutes')
                ->where('cutoff_minutes', '>=', self::EVENING_CUTOFF_MIN_MINUTES)
                ->orderBy('cutoff_minutes')
                ->orderByDesc('stat_date')
                ->first(['store_id', 'stat_date', 'cutoff_minutes']);

            $busiestDay = StoreDailyStat::query()
                ->selectRaw('stat_date, ROUND(AVG(avg_wait_group), 1) as hk_avg_wg, MAX(peak_wait_group) as max_wg')
                ->groupBy('stat_date')
                ->havingRaw('COUNT(*) >= 10')
                ->orderByDesc('hk_avg_wg')
                ->first();

            return [
                'total_samples' => $totalSamples,
                'total_daily_rows' => StoreDailyStat::query()->count(),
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

    /**
     * @return array{
     *     current_start: CarbonImmutable,
     *     current_end: CarbonImmutable,
     *     previous_start: ?CarbonImmutable,
     *     previous_end: ?CarbonImmutable,
     *     compare: bool,
     *     granularity: string
     * }
     */
    protected function resolveWindow(
        string $range,
        CarbonImmutable $earliest,
        CarbonImmutable $latest,
        bool $compare,
    ): array {
        $days = self::RANGES[$range]['days'];

        if ($days === null) {
            return [
                'current_start' => $earliest,
                'current_end' => $latest,
                'previous_start' => null,
                'previous_end' => null,
                'compare' => false,
                'granularity' => 'month',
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
            $days <= 90 => 'day',
            $days <= 365 => 'week',
            default => 'month',
        };

        return [
            'current_start' => $currentStart,
            'current_end' => $currentEnd,
            'previous_start' => $hasPrevious ? $previousStart : null,
            'previous_end' => $hasPrevious ? $previousEnd : null,
            'compare' => $compare && $hasPrevious,
            'granularity' => $granularity,
        ];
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
                COUNT(*) as store_days,
                SUM(sample_count) as total_samples
            ", [
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EARLY_CUTOFF_MAX_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
            ])
            ->first();
    }

    /**
     * @param  Collection<int, Store>  $stores
     * @param  array<string, mixed>  $window
     * @return list<array<string, mixed>>
     */
    protected function buildLeaderboard(
        Collection $stores,
        array $window,
        string $dayType,
        string $wgCol,
        string $wtCol,
        string $mode,
    ): array {
        $storeIds = $stores->keys()->all();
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

        $previousStats = $window['previous_start'] !== null && $window['previous_end'] !== null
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

        $rows = [];
        foreach ($currentStats as $storeId => $stat) {
            $store = $stores->get((int) $storeId);
            if ($store === null) {
                continue;
            }

            $prev = $previousStats->get($storeId);
            $avgWg = $stat->avg_wait_group !== null ? round((float) $stat->avg_wait_group, 1) : 0.0;
            $prevAvgWg = $prev?->avg_wait_group !== null ? round((float) $prev->avg_wait_group, 1) : null;
            $avgWt = $stat->avg_wait_time !== null ? round((float) $stat->avg_wait_time, 1) : 0.0;
            $prevAvgWt = $prev?->avg_wait_time !== null ? round((float) $prev->avg_wait_time, 1) : null;
            $avgCutoff = $stat->avg_cutoff_minutes !== null ? round((float) $stat->avg_cutoff_minutes, 1) : null;
            $prevAvgCutoff = $prev?->avg_cutoff_minutes !== null ? round((float) $prev->avg_cutoff_minutes, 1) : null;
            $daysTracked = (int) $stat->days_tracked;
            $eveningCutoffDays = (int) $stat->evening_cutoff_days;
            $earlyCutoffDays = (int) $stat->early_cutoff_days;

            $minsPerGroup = $avgWg >= 1.0 ? round($avgWt / $avgWg, 2) : null;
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
                'wait_group_delta_pct' => $this->percentDelta($avgWg, $prevAvgWg),
                'peak_wait_group' => (int) $stat->peak_wait_group,
                'avg_wait_time' => $avgWt,
                'prev_avg_wait_time' => $prevAvgWt,
                'wait_time_delta_pct' => $this->percentDelta($avgWt, $prevAvgWt),
                'quick_wait_rate' => $stat->quick_wait_rate !== null ? round((float) $stat->quick_wait_rate, 1) : null,
                'avg_cutoff_minutes' => $avgCutoff,
                'prev_avg_cutoff_minutes' => $prevAvgCutoff,
                'avg_cutoff_formatted' => self::formatMinutes($avgCutoff),
                'cutoff_delta_minutes' => ($avgCutoff !== null && $prevAvgCutoff !== null)
                    ? (int) round($avgCutoff - $prevAvgCutoff)
                    : null,
                'evening_cutoff_days' => $eveningCutoffDays,
                'early_cutoff_rate' => $daysTracked > 0 ? round(($earlyCutoffDays / $daysTracked) * 100, 1) : 0.0,
                'cutoff_frequency_rate' => $daysTracked > 0 ? round(($eveningCutoffDays / $daysTracked) * 100, 1) : 0.0,
                'mins_per_group' => $minsPerGroup,
                'prev_mins_per_group' => $prevMinsPerGroup,
                'sparkline' => $sparklines[$storeId] ?? [],
            ];
        }

        $previousRanks = $this->computePreviousRanks($rows, $mode);

        usort($rows, fn (array $a, array $b): int => $this->compareLeaderboardRows($a, $b, $mode));

        foreach ($rows as $index => &$row) {
            $rank = $index + 1;
            $prevRank = $previousRanks[$row['store_id']] ?? null;
            $row['rank'] = $rank;
            $row['previous_rank'] = $prevRank;
            $row['rank_change'] = $prevRank !== null ? ($prevRank - $rank) : null;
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
                SUM(CASE WHEN cutoff_minutes BETWEEN ? AND ? THEN 1 ELSE 0 END) as early_cutoff_days
            ", [
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EVENING_CUTOFF_MIN_MINUTES,
                self::EARLY_CUTOFF_MAX_MINUTES,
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
                'cutoff' => $row['prev_avg_cutoff_minutes'] !== null,
                'efficiency' => $row['prev_mins_per_group'] !== null,
                default => false,
            };
        }));

        usort($eligible, function (array $a, array $b) use ($mode): int {
            return match ($mode) {
                'busiest' => $b['prev_avg_wait_group'] <=> $a['prev_avg_wait_group'],
                'fastest' => $a['prev_avg_wait_time'] <=> $b['prev_avg_wait_time'],
                'cutoff' => $a['prev_avg_cutoff_minutes'] <=> $b['prev_avg_cutoff_minutes'],
                'efficiency' => $a['prev_mins_per_group'] <=> $b['prev_mins_per_group'],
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
            'fastest' => $a['avg_wait_time'] <=> $b['avg_wait_time']
                ?: ($b['quick_wait_rate'] ?? -1) <=> ($a['quick_wait_rate'] ?? -1),
            'cutoff' => $this->compareNullableAsc($a['avg_cutoff_minutes'], $b['avg_cutoff_minutes'])
                ?: $b['evening_cutoff_days'] <=> $a['evening_cutoff_days'],
            'trending' => $this->compareNullableDesc($a['wait_group_delta_pct'], $b['wait_group_delta_pct'])
                ?: $b['avg_wait_group'] <=> $a['avg_wait_group'],
            'efficiency' => $this->compareNullableAsc($a['mins_per_group'], $b['mins_per_group'])
                ?: $b['avg_wait_group'] <=> $a['avg_wait_group'],
            default => $b['avg_wait_group'] <=> $a['avg_wait_group']
                ?: $b['avg_wait_time'] <=> $a['avg_wait_time'],
        };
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

        $bucketExpr = match ($granularity) {
            'month' => "DATE_FORMAT(stat_date, '%Y-%m')",
            'week' => "DATE_FORMAT(DATE_SUB(stat_date, INTERVAL WEEKDAY(stat_date) DAY), '%Y-%m-%d')",
            default => 'stat_date',
        };

        if ($trendBreakdown === 'region' && $region === 'all') {
            return $this->buildRegionalTrend($window, $dayType, $metricExpr, $bucketExpr, $trendMetric);
        }

        $currentPoints = $this->baseQuery($window['current_start'], $window['current_end'], $storeIds, $dayType)
            ->selectRaw("{$bucketExpr} as bucket, {$metricExpr} as metric_value")
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        $labels = [];
        $currentData = [];
        foreach ($currentPoints as $point) {
            $labels[] = $this->formatBucketLabel((string) $point->bucket, $granularity);
            $currentData[] = $point->metric_value !== null ? (float) $point->metric_value : null;
        }

        $series = [
            [
                'name' => '今期',
                'data' => $currentData,
            ],
        ];

        if ($window['compare'] && $window['previous_start'] !== null && $window['previous_end'] !== null) {
            $previousPoints = $this->baseQuery($window['previous_start'], $window['previous_end'], $storeIds, $dayType)
                ->selectRaw("{$bucketExpr} as bucket, {$metricExpr} as metric_value")
                ->groupBy('bucket')
                ->orderBy('bucket')
                ->get()
                ->values();

            $prevData = [];
            $count = count($labels);
            for ($i = 0; $i < $count; $i++) {
                $val = $previousPoints->get($i)?->metric_value;
                $prevData[] = $val !== null ? (float) $val : null;
            }

            $series[] = [
                'name' => '上期對比',
                'data' => $prevData,
            ];
        }

        return [
            'granularity' => $granularity,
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
        string $bucketExpr,
        string $trendMetric,
    ): array {
        $granularity = $window['granularity'];
        $query = StoreDailyStat::query()
            ->join('stores', 'stores.id', '=', 'store_daily_stats.store_id')
            ->whereBetween('store_daily_stats.stat_date', [
                $window['current_start']->toDateString(),
                $window['current_end']->toDateString(),
            ]);

        if ($dayType === 'weekday') {
            $query->whereIn('store_daily_stats.day_of_week', [1, 2, 3, 4, 5]);
        } elseif ($dayType === 'weekend') {
            $query->whereIn('store_daily_stats.day_of_week', [0, 6]);
        }

        $rows = $query
            ->selectRaw("stores.region, {$bucketExpr} as bucket, {$metricExpr} as metric_value")
            ->groupBy('stores.region', 'bucket')
            ->orderBy('bucket')
            ->get();

        $buckets = $rows->pluck('bucket')->unique()->sort()->values()->all();
        $regions = ['香港島', '九龍', '新界'];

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

        return [
            'granularity' => $granularity,
            'metric' => $trendMetric,
            'breakdown' => 'region',
            'labels' => array_map(
                fn (string $b): string => $this->formatBucketLabel($b, $granularity),
                $buckets,
            ),
            'series' => $series,
        ];
    }

    protected function formatBucketLabel(string $bucket, string $granularity): string
    {
        if ($granularity === 'month') {
            return $bucket;
        }

        $date = CarbonImmutable::parse($bucket);

        return $granularity === 'week'
            ? $date->format('y/m/d')
            : $date->format('m/d');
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

        $storeDays = (int) ($current?->store_days ?? 0);
        $earlyCutoffRate = $storeDays > 0
            ? round(((int) ($current?->early_cutoff_days ?? 0) / $storeDays) * 100, 1)
            : 0.0;

        $busiest = collect($leaderboard)->sortByDesc('avg_wait_group')->first();
        $easiest = collect($leaderboard)->sortBy('avg_wait_time')->first();
        $rising = collect($leaderboard)
            ->filter(fn (array $row): bool => $row['wait_group_delta_pct'] !== null && $row['days_tracked'] >= 3)
            ->sortByDesc('wait_group_delta_pct')
            ->first();

        return [
            'avg_wait_group' => [
                'value' => $avgWg,
                'previous' => $prevAvgWg,
                'delta_pct' => $this->percentDelta($avgWg, $prevAvgWg),
                'peak_value' => (int) ($current?->peak_wait_group ?? 0),
            ],
            'avg_wait_time' => [
                'value' => $avgWt,
                'previous' => $prevAvgWt,
                'delta_pct' => $this->percentDelta($avgWt, $prevAvgWt),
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

    protected function percentDelta(float $current, ?float $previous): ?float
    {
        if ($previous === null || $previous <= 0.0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }
}
