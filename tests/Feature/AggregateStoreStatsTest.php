<?php

use App\Enums\StoreStatus;
use App\Models\Record;
use App\Models\Statistic;
use App\Models\Store;
use App\Models\StoreDailyStat;
use App\Models\StoreHourlyStat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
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

function insertTestRecord(int $storeId, string $timestamp, int $waitGroup, int $waitTime): void
{
    $record = new Record([
        'store_id' => $storeId,
        'wait_group' => $waitGroup,
        'wait_time' => $waitTime,
    ]);
    $record->created_at = $timestamp;
    $record->updated_at = $timestamp;
    $record->save();
}

it('aggregates raw records and prioritizes evening cutoffs into hourly and daily rollup tables', function () {
    $store = createAggregationTestStore(990001, '旺角測試店');
    $targetDate = '2031-05-10'; // Saturday (day_of_week = 6)

    // Lunch hour 12:00 (2 samples, both <= 15 min)
    insertTestRecord($store->id, "{$targetDate} 12:00:00", 10, 10);
    insertTestRecord($store->id, "{$targetDate} 12:30:00", 20, 14);

    // Tea hour 15:00 (1 sample, <= 15 min)
    insertTestRecord($store->id, "{$targetDate} 15:15:00", 6, 8);

    // Dinner hour 19:00 (2 samples, neither <= 15 min)
    insertTestRecord($store->id, "{$targetDate} 19:00:00", 80, 70);
    insertTestRecord($store->id, "{$targetDate} 19:30:00", 100, 90);

    // Outside operating window (09:00) — captured in hourly, excluded from daily operating average
    insertTestRecord($store->id, "{$targetDate} 09:00:00", 0, 0);

    // Pre-open (09:30), midday (12:40), and evening (19:45) cutoffs: evening cutoff takes priority
    Statistic::create(['store_id' => $store->id, 'cutoff' => "{$targetDate} 09:30:00"]);
    Statistic::create(['store_id' => $store->id, 'cutoff' => "{$targetDate} 12:40:00"]);
    Statistic::create(['store_id' => $store->id, 'cutoff' => "{$targetDate} 19:45:00"]);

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
        ->and($daily->avg_wait_group)->toBe(37.0)
        ->and($daily->peak_wait_group)->toBe(100)
        ->and($daily->peak_hour)->toBe(19)
        ->and($daily->lunch_avg_wait_group)->toBe(15.0)
        ->and($daily->tea_avg_wait_group)->toBe(6.0)
        ->and($daily->dinner_avg_wait_group)->toBe(90.0)
        ->and($daily->quick_wait_rate)->toBe(60.0)
        ->and($daily->cutoff_time)->toBe('19:45:00')
        ->and($daily->cutoff_minutes)->toBe(1185);
});

it('replaces stale rows cleanly on re-aggregation and supports multi-chunk ranges', function () {
    $store = createAggregationTestStore(990002, '沙田測試店', '新界');

    // Span 40 days (> 31-day chunk size)
    insertTestRecord($store->id, '2031-05-01 18:15:00', 40, 35);
    insertTestRecord($store->id, '2031-06-05 19:15:00', 60, 50);

    // Seed a stale hourly row for an hour with no raw record
    StoreHourlyStat::create([
        'store_id' => $store->id,
        'stat_date' => '2031-05-01',
        'hour' => 13,
        'day_of_week' => 4,
        'sample_count' => 1,
        'avg_wait_group' => 99,
        'max_wait_group' => 99,
        'avg_wait_time' => 99,
        'max_wait_time' => 99,
        'quick_wait_count' => 0,
    ]);

    $this->artisan('app:aggregate-store-stats', [
        '--from' => '2031-05-01',
        '--to' => '2031-06-10',
    ])->assertSuccessful();

    // Stale hour 13 row must be removed, both chunks aggregated
    expect(StoreHourlyStat::query()->where('store_id', $store->id)->whereDate('stat_date', '2031-05-01')->pluck('hour')->all())->toBe([18])
        ->and(StoreDailyStat::query()->where('store_id', $store->id)->whereBetween('stat_date', ['2031-05-01', '2031-06-10'])->count())->toBe(2);
});

it('validates command arguments cleanly without throwing raw exceptions', function () {
    $this->artisan('app:aggregate-store-stats', [
        '--all' => true,
        '--from' => '2031-05-01',
    ])->assertFailed();

    $this->artisan('app:aggregate-store-stats', [
        '--from' => 'not-a-date',
    ])->assertFailed();

    $this->artisan('app:aggregate-store-stats', [
        '--from' => '2031-05-10',
        '--to' => '2031-05-01',
    ])->assertFailed();

    $this->artisan('app:aggregate-store-stats', [
        '--from' => '2031-05-01',
        '--to' => '2031-05-01',
        '--db-timezone' => 'INVALID',
    ])->assertFailed();
});

it('records evening cutoff even when an earlier midday OFF row already exists for the day', function () {
    config([
        'services.sushiro.base_url' => 'https://crm.example.test/api/2.0/',
        'services.sushiro.region' => 'HK',
        'services.sushiro.guid' => 'test-client-guid',
    ]);

    Http::preventStrayRequests();

    $store = createAggregationTestStore(990003, '銅鑼灣測試店', '香港島');

    // Simulate an earlier midday pause at 12:30
    $this->travelTo(now()->setDate(2031, 5, 10)->setTime(12, 30, 0));
    Statistic::create([
        'store_id' => $store->id,
        'cutoff' => '2031-05-10 12:30:00',
    ]);

    // Later at 19:40, ticketing goes OFF for the evening
    $this->travelTo(now()->setDate(2031, 5, 10)->setTime(19, 40, 0));

    Http::fake([
        'crm.example.test/api/2.0/info/storelist*' => Http::response([[
            'id' => 990003,
            'name' => '銅鑼灣測試店',
            'storeStatus' => 'OPEN',
            'waitingGroup' => 50,
            'wait' => 45,
            'localTicketingStatus' => 'OFF',
        ]]),
        'crm.example.test/api/2.0/remote/groupqueues*' => Http::response([
            'mixedQueue' => ['101', '102'],
        ]),
    ]);

    $this->artisan('app:get-stores-group-queues')->assertSuccessful();
    // Running again at 19:41 should NOT duplicate the evening cutoff
    $this->travelTo(now()->setDate(2031, 5, 10)->setTime(19, 41, 0));
    $this->artisan('app:get-stores-group-queues')->assertSuccessful();

    $cutoffs = Statistic::query()
        ->where('store_id', $store->id)
        ->whereDate('cutoff', '2031-05-10')
        ->orderBy('cutoff')
        ->pluck('cutoff')
        ->all();

    expect($cutoffs)->toBe([
        '2031-05-10 12:30:00',
        '2031-05-10 19:40:00',
    ]);
});
