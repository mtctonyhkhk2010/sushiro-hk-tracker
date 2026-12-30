<?php

use App\Enums\StoreStatus;
use App\Models\Record;
use App\Models\Statistic;
use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Models\StoreHourlyStat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use MatanYadaev\EloquentSpatial\Objects\Point;

uses(DatabaseTransactions::class);

function createAggregationTestStore(int $remoteId, string $name = '測試分店', string $region = '九龍'): Store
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

it('aggregates raw records and valid cutoffs into hourly and daily rollup tables', function () {
    $store = createAggregationTestStore(990001, '旺角測試店');
    $targetDate = '2031-05-10'; // Saturday (day_of_week = 6)

    $insertRecord = static function (int $storeId, string $timestamp, int $waitGroup, int $waitTime): void {
        $record = new Record([
            'store_id' => $storeId,
            'wait_group' => $waitGroup,
            'wait_time' => $waitTime,
        ]);
        $record->created_at = $timestamp;
        $record->updated_at = $timestamp;
        $record->save();
    };

    // Lunch hour 12:00 (2 samples, both <= 15 min)
    $insertRecord($store->id, "{$targetDate} 12:00:00", 10, 10);
    $insertRecord($store->id, "{$targetDate} 12:30:00", 20, 14);

    // Tea hour 15:00 (1 sample, <= 15 min)
    $insertRecord($store->id, "{$targetDate} 15:15:00", 6, 8);

    // Dinner hour 19:00 (2 samples, neither <= 15 min)
    $insertRecord($store->id, "{$targetDate} 19:00:00", 80, 70);
    $insertRecord($store->id, "{$targetDate} 19:30:00", 100, 90);

    // Outside operating window (09:00) — captured in hourly, excluded from daily operating average
    $insertRecord($store->id, "{$targetDate} 09:00:00", 0, 0);

    // Pre-open cutoff noise (09:30) should be ignored, valid evening cutoff (19:45) kept
    Statistic::create([
        'store_id' => $store->id,
        'cutoff' => "{$targetDate} 09:30:00",
    ]);
    Statistic::create([
        'store_id' => $store->id,
        'cutoff' => "{$targetDate} 19:45:00",
    ]);

    $this->artisan('app:aggregate-store-stats', [
        '--from' => $targetDate,
        '--to' => $targetDate,
    ])->assertSuccessful();

    $hourly = StoreHourlyStat::query()
        ->where('store_id', $store->id)
        ->whereDate('stat_date', $targetDate)
        ->orderBy('hour')
        ->get()
        ->keyBy('hour');

    expect($hourly)->toHaveCount(4)
        ->and($hourly[12]->sample_count)->toBe(2)
        ->and($hourly[12]->avg_wait_group)->toBe(15.0)
        ->and($hourly[12]->max_wait_group)->toBe(20)
        ->and($hourly[12]->avg_wait_time)->toBe(12.0)
        ->and($hourly[12]->quick_wait_count)->toBe(2)
        ->and($hourly[19]->avg_wait_group)->toBe(90.0)
        ->and($hourly[19]->max_wait_group)->toBe(100)
        ->and($hourly[19]->quick_wait_count)->toBe(0);

    $daily = StoreDailyStat::query()
        ->where('store_id', $store->id)
        ->whereDate('stat_date', $targetDate)
        ->first();

    expect($daily)->not->toBeNull()
        ->and($daily->day_of_week)->toBe(6)
        ->and($daily->active_hours)->toBe(3)
        ->and($daily->sample_count)->toBe(5)
        // Equal-weight mean of hourly averages: (15 + 6 + 90) / 3 = 37.0
        ->and($daily->avg_wait_group)->toBe(37.0)
        ->and($daily->peak_wait_group)->toBe(100)
        ->and($daily->peak_hour)->toBe(19)
        ->and($daily->lunch_avg_wait_group)->toBe(15.0)
        ->and($daily->tea_avg_wait_group)->toBe(6.0)
        ->and($daily->dinner_avg_wait_group)->toBe(90.0)
        // 3 of 5 operating-hour samples had wait_time <= 15
        ->and($daily->quick_wait_rate)->toBe(60.0)
        ->and($daily->cutoff_time)->toBe('19:45:00')
        ->and($daily->cutoff_minutes)->toBe(1185);
});

it('is idempotent when re-running aggregation on the same date range', function () {
    $store = createAggregationTestStore(990002, '沙田測試店', '新界');
    $targetDate = '2031-05-11';

    $record = new Record([
        'store_id' => $store->id,
        'wait_group' => 40,
        'wait_time' => 35,
    ]);
    $record->created_at = "{$targetDate} 18:15:00";
    $record->updated_at = "{$targetDate} 18:15:00";
    $record->save();

    $this->artisan('app:aggregate-store-stats', [
        '--from' => $targetDate,
        '--to' => $targetDate,
    ])->assertSuccessful();

    $this->artisan('app:aggregate-store-stats', [
        '--from' => $targetDate,
        '--to' => $targetDate,
    ])->assertSuccessful();

    expect(StoreHourlyStat::query()->where('store_id', $store->id)->whereDate('stat_date', $targetDate)->count())->toBe(1)
        ->and(StoreDailyStat::query()->where('store_id', $store->id)->whereDate('stat_date', $targetDate)->count())->toBe(1);
});
