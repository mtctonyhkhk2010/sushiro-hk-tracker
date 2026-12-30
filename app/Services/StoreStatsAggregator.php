<?php

namespace App\Services;

use App\Models\Record;
use App\Models\Statistic;
use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Models\StoreHourlyStat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StoreStatsAggregator
{
    private const int OPERATING_START_HOUR = 11;

    private const int OPERATING_END_HOUR = 21;

    private const int CUTOFF_START_HOUR = 11;

    private const int CUTOFF_END_HOUR = 22;

    private const int EVENING_CUTOFF_START_HOUR = 17;

    private const int QUICK_WAIT_THRESHOLD_MINUTES = 15;

    private const int CHUNK_DAYS = 31;

    /**
     * Aggregate raw records and cutoffs for the given inclusive date range.
     *
     * @param  null|callable(string, string, int, int): void  $onChunk
     * @return array{hourly_rows: int, daily_rows: int, chunks: int}
     */
    public function aggregateRange(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $dbTimezone = null,
        ?callable $onChunk = null,
    ): array {
        $start = CarbonImmutable::instance($from)->startOfDay();
        $end = CarbonImmutable::instance($to)->startOfDay();

        if ($start->greaterThan($end)) {
            throw new InvalidArgumentException('The start date must be on or before the end date.');
        }

        $storeIds = Store::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($storeIds === []) {
            return ['hourly_rows' => 0, 'daily_rows' => 0, 'chunks' => 0];
        }

        $timestamp = $this->timestampForSession($dbTimezone);

        return $this->withDatabaseTimezone($dbTimezone, function () use ($start, $end, $storeIds, $timestamp, $onChunk): array {
            $totalHourly = 0;
            $totalDaily = 0;
            $chunks = 0;

            $cursor = $start;
            while ($cursor->lessThanOrEqualTo($end)) {
                $chunkEnd = $cursor->addDays(self::CHUNK_DAYS - 1);
                if ($chunkEnd->greaterThan($end)) {
                    $chunkEnd = $end;
                }

                [$hourlyCount, $dailyCount] = DB::transaction(function () use ($cursor, $chunkEnd, $storeIds, $timestamp): array {
                    $hourly = $this->aggregateHourlyChunk($cursor, $chunkEnd, $storeIds, $timestamp);
                    $daily = $this->aggregateDailyChunk($cursor, $chunkEnd, $storeIds, $timestamp);

                    return [$hourly, $daily];
                });

                $totalHourly += $hourlyCount;
                $totalDaily += $dailyCount;
                $chunks++;

                if ($onChunk !== null) {
                    $onChunk($cursor->toDateString(), $chunkEnd->toDateString(), $hourlyCount, $dailyCount);
                }

                $cursor = $chunkEnd->addDay();
            }

            return [
                'hourly_rows' => $totalHourly,
                'daily_rows' => $totalDaily,
                'chunks' => $chunks,
            ];
        });
    }

    /**
     * Determine the earliest and latest dates present in records or statistics.
     *
     * @return null|array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public function resolveHistoricalBounds(?string $dbTimezone = null): ?array
    {
        $storeIds = Store::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($storeIds === []) {
            return null;
        }

        return $this->withDatabaseTimezone($dbTimezone, function () use ($storeIds): ?array {
            $minRecordDate = null;
            $maxRecordDate = null;

            foreach ($storeIds as $storeId) {
                $first = Record::query()
                    ->where('store_id', $storeId)
                    ->orderBy('created_at')
                    ->value('created_at');

                $last = Record::query()
                    ->where('store_id', $storeId)
                    ->orderByDesc('created_at')
                    ->value('created_at');

                if ($first !== null) {
                    $firstDate = CarbonImmutable::parse($first)->startOfDay();
                    if ($minRecordDate === null || $firstDate->lessThan($minRecordDate)) {
                        $minRecordDate = $firstDate;
                    }
                }

                if ($last !== null) {
                    $lastDate = CarbonImmutable::parse($last)->startOfDay();
                    if ($maxRecordDate === null || $lastDate->greaterThan($maxRecordDate)) {
                        $maxRecordDate = $lastDate;
                    }
                }
            }

            $cutoffBounds = Statistic::query()
                ->selectRaw('MIN(cutoff) as min_date, MAX(cutoff) as max_date')
                ->first();

            $mins = array_filter([
                $minRecordDate,
                $cutoffBounds?->min_date ? CarbonImmutable::parse($cutoffBounds->min_date)->startOfDay() : null,
            ]);
            $maxs = array_filter([
                $maxRecordDate,
                $cutoffBounds?->max_date ? CarbonImmutable::parse($cutoffBounds->max_date)->startOfDay() : null,
            ]);

            if ($mins === [] || $maxs === []) {
                return null;
            }

            return [
                'from' => collect($mins)->min(),
                'to' => collect($maxs)->max(),
            ];
        });
    }

    /**
     * @param  list<int>  $storeIds
     */
    protected function aggregateHourlyChunk(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $storeIds,
        string $timestamp,
    ): int {
        StoreHourlyStat::query()
            ->whereBetween('stat_date', [$from->toDateString(), $to->toDateString()])
            ->delete();

        $rows = Record::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->selectRaw('
                store_id,
                DATE(created_at) as stat_date,
                HOUR(created_at) as hour,
                (DAYOFWEEK(created_at) - 1) as day_of_week,
                COUNT(*) as sample_count,
                ROUND(AVG(wait_group), 2) as avg_wait_group,
                MAX(wait_group) as max_wait_group,
                ROUND(AVG(wait_time), 2) as avg_wait_time,
                MAX(wait_time) as max_wait_time,
                SUM(CASE WHEN wait_time <= ? THEN 1 ELSE 0 END) as quick_wait_count
            ', [self::QUICK_WAIT_THRESHOLD_MINUTES])
            ->groupBy('store_id', DB::raw('DATE(created_at)'), DB::raw('HOUR(created_at)'), DB::raw('DAYOFWEEK(created_at) - 1'))
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $payload = [];

        foreach ($rows as $row) {
            $payload[] = [
                'store_id' => (int) $row->store_id,
                'stat_date' => (string) $row->stat_date,
                'hour' => (int) $row->hour,
                'day_of_week' => (int) $row->day_of_week,
                'sample_count' => (int) $row->sample_count,
                'avg_wait_group' => (float) $row->avg_wait_group,
                'max_wait_group' => (int) $row->max_wait_group,
                'avg_wait_time' => (float) $row->avg_wait_time,
                'max_wait_time' => (int) $row->max_wait_time,
                'quick_wait_count' => (int) $row->quick_wait_count,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        foreach (array_chunk($payload, 1000) as $batch) {
            StoreHourlyStat::query()->insert($batch);
        }

        return count($payload);
    }

    /**
     * @param  list<int>  $storeIds
     */
    protected function aggregateDailyChunk(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $storeIds,
        string $timestamp,
    ): int {
        StoreDailyStat::query()
            ->whereBetween('stat_date', [$from->toDateString(), $to->toDateString()])
            ->delete();

        $hourlyRows = StoreHourlyStat::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('stat_date', [$from->toDateString(), $to->toDateString()])
            ->whereBetween('hour', [self::OPERATING_START_HOUR, self::OPERATING_END_HOUR])
            ->get([
                'store_id',
                'stat_date',
                'hour',
                'day_of_week',
                'sample_count',
                'avg_wait_group',
                'max_wait_group',
                'avg_wait_time',
                'max_wait_time',
                'quick_wait_count',
            ]);

        $cutoffs = Statistic::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('cutoff', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereRaw('HOUR(cutoff) BETWEEN ? AND ?', [self::CUTOFF_START_HOUR, self::CUTOFF_END_HOUR])
            ->selectRaw('
                store_id,
                DATE(cutoff) as stat_date,
                MIN(CASE WHEN HOUR(cutoff) >= ? THEN cutoff ELSE NULL END) as first_evening_cutoff,
                MIN(cutoff) as first_any_cutoff
            ', [self::EVENING_CUTOFF_START_HOUR])
            ->groupBy('store_id', DB::raw('DATE(cutoff)'))
            ->get()
            ->keyBy(fn (object $row): string => $row->store_id.'|'.$row->stat_date);

        $grouped = [];
        foreach ($hourlyRows as $row) {
            $dateStr = $row->stat_date->toDateString();
            $key = $row->store_id.'|'.$dateStr;
            $grouped[$key][] = $row;
        }

        if ($grouped === []) {
            return 0;
        }

        $payload = [];

        foreach ($grouped as $key => $hours) {
            $first = $hours[0];
            $storeId = (int) $first->store_id;
            $statDate = $first->stat_date->toDateString();
            $dayOfWeek = (int) $first->day_of_week;

            $sampleCount = 0;
            $quickWaitCount = 0;
            $sumWaitGroup = 0.0;
            $sumWaitTime = 0.0;
            $peakWaitGroup = 0;
            $peakWaitGroupAvg = -1.0;
            $peakHour = null;
            $peakWaitTime = 0;

            $lunchWg = [];
            $lunchWt = [];
            $teaWg = [];
            $teaWt = [];
            $dinnerWg = [];
            $dinnerWt = [];

            foreach ($hours as $h) {
                $hour = (int) $h->hour;
                $avgWg = (float) $h->avg_wait_group;
                $maxWg = (int) $h->max_wait_group;
                $avgWt = (float) $h->avg_wait_time;
                $maxWt = (int) $h->max_wait_time;

                $sampleCount += (int) $h->sample_count;
                $quickWaitCount += (int) $h->quick_wait_count;
                $sumWaitGroup += $avgWg;
                $sumWaitTime += $avgWt;

                if ($maxWg > $peakWaitGroup || ($maxWg === $peakWaitGroup && $maxWg > 0 && $avgWg > $peakWaitGroupAvg)) {
                    $peakWaitGroup = $maxWg;
                    $peakWaitGroupAvg = $avgWg;
                    $peakHour = $hour;
                }

                if ($maxWt > $peakWaitTime) {
                    $peakWaitTime = $maxWt;
                }

                if ($hour >= 11 && $hour <= 14) {
                    $lunchWg[] = $avgWg;
                    $lunchWt[] = $avgWt;
                } elseif ($hour >= 15 && $hour <= 17) {
                    $teaWg[] = $avgWg;
                    $teaWt[] = $avgWt;
                } elseif ($hour >= 18 && $hour <= 21) {
                    $dinnerWg[] = $avgWg;
                    $dinnerWt[] = $avgWt;
                }
            }

            $activeHours = count($hours);
            $cutoffRow = $cutoffs->get($key);
            $cutoffTime = null;
            $cutoffMinutes = null;

            $chosenCutoff = $cutoffRow?->first_evening_cutoff ?? $cutoffRow?->first_any_cutoff;
            if ($chosenCutoff !== null) {
                $cutoffCarbon = CarbonImmutable::parse($chosenCutoff);
                $cutoffTime = $cutoffCarbon->format('H:i:s');
                $cutoffMinutes = ($cutoffCarbon->hour * 60) + $cutoffCarbon->minute;
            }

            $payload[] = [
                'store_id' => $storeId,
                'stat_date' => $statDate,
                'day_of_week' => $dayOfWeek,
                'sample_count' => $sampleCount,
                'active_hours' => $activeHours,
                'avg_wait_group' => round($sumWaitGroup / $activeHours, 2),
                'peak_wait_group' => $peakWaitGroup,
                'peak_hour' => $peakWaitGroup > 0 ? $peakHour : null,
                'avg_wait_time' => round($sumWaitTime / $activeHours, 2),
                'peak_wait_time' => $peakWaitTime,
                'lunch_avg_wait_group' => $this->averageOrNull($lunchWg),
                'lunch_avg_wait_time' => $this->averageOrNull($lunchWt),
                'tea_avg_wait_group' => $this->averageOrNull($teaWg),
                'tea_avg_wait_time' => $this->averageOrNull($teaWt),
                'dinner_avg_wait_group' => $this->averageOrNull($dinnerWg),
                'dinner_avg_wait_time' => $this->averageOrNull($dinnerWt),
                'quick_wait_rate' => $sampleCount > 0 ? round(($quickWaitCount / $sampleCount) * 100, 2) : null,
                'cutoff_time' => $cutoffTime,
                'cutoff_minutes' => $cutoffMinutes,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        foreach (array_chunk($payload, 1000) as $batch) {
            StoreDailyStat::query()->insert($batch);
        }

        return count($payload);
    }

    /**
     * @param  list<float>  $values
     */
    protected function averageOrNull(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        return round(array_sum($values) / count($values), 2);
    }

    protected function timestampForSession(?string $dbTimezone): string
    {
        if ($dbTimezone === null || $dbTimezone === '') {
            return now()->toDateTimeString();
        }

        return now()->setTimezone($dbTimezone)->toDateTimeString();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withDatabaseTimezone(?string $dbTimezone, callable $callback): mixed
    {
        if ($dbTimezone === null || $dbTimezone === '') {
            return $callback();
        }

        if (! preg_match('/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $dbTimezone)) {
            throw new InvalidArgumentException("Invalid database timezone offset: {$dbTimezone}");
        }

        $previousTimezone = DB::selectOne('SELECT @@session.time_zone as tz')->tz ?? 'SYSTEM';
        DB::statement('SET SESSION time_zone = ?', [$dbTimezone]);

        try {
            return $callback();
        } finally {
            DB::statement('SET SESSION time_zone = ?', [$previousTimezone]);
        }
    }
}
