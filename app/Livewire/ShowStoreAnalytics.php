<?php

namespace App\Livewire;

use App\Models\Store;
use App\Services\BranchAnalyticsService;
use App\Services\StoreAnalyticsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

class ShowStoreAnalytics extends Component
{
    public Store $store;

    #[Url(except: '91d')]
    public string $range = '91d';

    #[Url(except: 'all')]
    public string $dayType = 'all';

    #[Url(except: 'hk_avg')]
    public string $compareTarget = 'hk_avg';

    #[Url(except: 'wait_group')]
    public string $trendMetric = 'wait_group';

    #[Url(except: 'wait_group')]
    public string $heatmapMetric = 'wait_group';

    public function mount(Store $store, BranchAnalyticsService $branchAnalytics, StoreAnalyticsService $overview): void
    {
        $this->store = $store;
        $this->range = $branchAnalytics->normalizeRange($this->range);
        $this->dayType = $overview->normalizeDayType($this->dayType);
        $this->trendMetric = in_array($this->trendMetric, ['wait_group', 'wait_time', 'cutoff'], true)
            ? $this->trendMetric
            : 'wait_group';
        $this->heatmapMetric = in_array($this->heatmapMetric, ['wait_group', 'wait_time'], true)
            ? $this->heatmapMetric
            : 'wait_group';
        $this->compareTarget = $this->normalizeCompareTarget($this->compareTarget);
    }

    public function setRange(string $range): void
    {
        $this->range = app(BranchAnalyticsService::class)->normalizeRange($range, $this->range);
        $this->syncCharts(['trend', 'heatmap', 'hourly_curve']);
    }

    public function setTrendMetric(string $metric): void
    {
        if (! in_array($metric, ['wait_group', 'wait_time', 'cutoff'], true)) {
            return;
        }

        $this->trendMetric = $metric;
        $this->syncCharts(['trend']);
    }

    public function setHeatmapMetric(string $metric): void
    {
        if (! in_array($metric, ['wait_group', 'wait_time'], true)) {
            return;
        }

        $this->heatmapMetric = $metric;
        $this->syncCharts(['heatmap']);
    }

    public function switchStore(int $storeId): void
    {
        if ($storeId === $this->store->id || ! Store::query()->whereKey($storeId)->exists()) {
            return;
        }

        $compare = $this->compareTarget === 'store:'.$storeId ? 'hk_avg' : $this->compareTarget;

        $this->redirectRoute('statistic.store', [
            'store' => $storeId,
            'range' => $this->range,
            'dayType' => $this->dayType,
            'compareTarget' => $compare,
        ], navigate: true);
    }

    public function updatedDayType(): void
    {
        $this->dayType = app(StoreAnalyticsService::class)->normalizeDayType($this->dayType);
        $this->syncCharts(['trend', 'hourly_curve']);
    }

    public function updatedCompareTarget(): void
    {
        $this->compareTarget = $this->normalizeCompareTarget($this->compareTarget);
        $this->syncCharts(['trend', 'hourly_curve', 'rank_history', 'cutoff_history']);
    }

    /**
     * @return list<array{id: int, name: string, region: string}>
     */
    #[Computed]
    public function storeOptions(): array
    {
        return app(BranchAnalyticsService::class)->storeOptions();
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function analytics(): array
    {
        return app(BranchAnalyticsService::class)->getBranchAnalytics(
            store: $this->store,
            range: $this->range,
            dayType: $this->dayType,
            compareTarget: $this->compareTarget,
            trendMetric: $this->trendMetric,
            heatmapMetric: $this->heatmapMetric,
        );
    }

    public function render(): View
    {
        return view('livewire.show-store-analytics', [
            'ranges' => BranchAnalyticsService::RANGES,
            'dayTypes' => StoreAnalyticsService::DAY_TYPES,
        ])->title("{$this->store->name} 歷史數據分析");
    }

    protected function normalizeCompareTarget(string $target): string
    {
        if (in_array($target, ['hk_avg', 'region_avg'], true)) {
            return $target;
        }

        if (str_starts_with($target, 'store:')) {
            $otherId = (int) substr($target, 6);
            if ($otherId > 0 && $otherId !== $this->store->id && Store::query()->whereKey($otherId)->exists()) {
                return 'store:'.$otherId;
            }
        }

        return 'hk_avg';
    }

    /**
     * @param  list<string>  $charts
     */
    protected function syncCharts(array $charts): void
    {
        unset($this->analytics);
        $data = $this->analytics;
        $payload = [];

        foreach ($charts as $key) {
            if (array_key_exists($key, $data)) {
                $payload[$key] = $data[$key];
            }
        }

        $this->dispatch('branch-analytics-updated', payload: $payload);
    }
}
