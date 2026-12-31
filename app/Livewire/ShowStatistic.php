<?php

namespace App\Livewire;

use App\Services\StoreAnalyticsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Title('壽記數據分析')]
class ShowStatistic extends Component
{
    #[Url(except: '28d')]
    public string $range = '28d';

    #[Url(except: 'all')]
    public string $region = 'all';

    #[Url(except: 'all')]
    public string $dayType = 'all';

    #[Url(except: 'all')]
    public string $mealPeriod = 'all';

    #[Url(except: true)]
    public bool $compare = true;

    #[Url(except: 'wait_group')]
    public string $trendMetric = 'wait_group';

    #[Url(except: 'overall')]
    public string $trendBreakdown = 'overall';

    #[Url(except: 'busiest')]
    public string $mode = 'busiest';

    #[Url(except: 'all')]
    public string $hofYear = 'all';

    public string $search = '';

    public ?string $sortColumn = null;

    public string $sortDirection = 'desc';

    public function mount(StoreAnalyticsService $analytics): void
    {
        $this->range = $analytics->normalizeRange($this->range);
        $this->region = $analytics->normalizeRegion($this->region);
        $this->dayType = $analytics->normalizeDayType($this->dayType);
        $this->mealPeriod = $analytics->normalizeMealPeriod($this->mealPeriod);
        $this->mode = $analytics->normalizeMode($this->mode);
        $this->trendMetric = in_array($this->trendMetric, ['wait_group', 'wait_time', 'cutoff'], true)
            ? $this->trendMetric
            : 'wait_group';
        $this->trendBreakdown = ($this->region === 'all' && in_array($this->trendBreakdown, ['overall', 'region'], true))
            ? $this->trendBreakdown
            : 'overall';
        $this->hofYear = $analytics->normalizeHallOfFameYear($this->hofYear);
    }

    public function setHofYear(string $year): void
    {
        $this->hofYear = app(StoreAnalyticsService::class)->normalizeHallOfFameYear($year);
        unset($this->hallOfFame);
    }

    public function setRange(string $range): void
    {
        $normalized = app(StoreAnalyticsService::class)->normalizeRange($range, $this->range);
        $this->range = $normalized;

        $this->syncTrendChart();
    }

    public function setMode(string $mode): void
    {
        if (! array_key_exists($mode, StoreAnalyticsService::LEADERBOARD_MODES)) {
            return;
        }

        $this->mode = $mode;
        $this->sortColumn = null;
        $this->sortDirection = 'desc';
    }

    public function setTrendMetric(string $metric): void
    {
        if (! in_array($metric, ['wait_group', 'wait_time', 'cutoff'], true)) {
            return;
        }

        $this->trendMetric = $metric;
        $this->syncTrendChart();
    }

    public function setTrendBreakdown(string $breakdown): void
    {
        if (! in_array($breakdown, ['overall', 'region'], true)) {
            return;
        }

        $this->trendBreakdown = $this->region === 'all' ? $breakdown : 'overall';
        $this->syncTrendChart();
    }

    public function sortBy(string $column): void
    {
        $allowed = [
            'avg_wait_group',
            'peak_wait_group',
            'avg_wait_time',
            'quick_wait_rate',
            'avg_cutoff_minutes',
            'mins_per_group',
            'wait_group_delta_pct',
        ];

        if (! in_array($column, $allowed, true)) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = in_array($column, ['avg_wait_time', 'avg_cutoff_minutes', 'mins_per_group'], true)
                ? 'asc'
                : 'desc';
        }
    }

    public function updatedRegion(): void
    {
        $this->region = app(StoreAnalyticsService::class)->normalizeRegion($this->region);

        if ($this->region !== 'all') {
            $this->trendBreakdown = 'overall';
        }

        $this->syncTrendChart();
    }

    public function updatedDayType(): void
    {
        $this->dayType = app(StoreAnalyticsService::class)->normalizeDayType($this->dayType);
        $this->syncTrendChart();
    }

    public function updatedMealPeriod(): void
    {
        $this->mealPeriod = app(StoreAnalyticsService::class)->normalizeMealPeriod($this->mealPeriod);
        $this->syncTrendChart();
    }

    public function updatedCompare(): void
    {
        $this->syncTrendChart();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function regions(): array
    {
        return app(StoreAnalyticsService::class)->availableRegions();
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function hallOfFameYears(): array
    {
        return app(StoreAnalyticsService::class)->availableHallOfFameYears();
    }

    /**
     * @return null|array<string, mixed>
     */
    #[Computed]
    public function hallOfFame(): ?array
    {
        return app(StoreAnalyticsService::class)->getHallOfFame($this->hofYear);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function dashboard(): array
    {
        return app(StoreAnalyticsService::class)->getDashboard(
            range: $this->range,
            region: $this->region,
            dayType: $this->dayType,
            mealPeriod: $this->mealPeriod,
            compare: $this->compare && $this->range !== 'all',
            trendMetric: $this->trendMetric,
            trendBreakdown: $this->region === 'all' ? $this->trendBreakdown : 'overall',
            mode: $this->mode,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function filteredLeaderboard(): array
    {
        $rows = $this->dashboard['leaderboard'] ?? [];
        $needle = mb_strtolower(trim($this->search));

        if ($needle !== '') {
            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => str_contains(mb_strtolower((string) $row['name']), $needle)
                    || str_contains(mb_strtolower((string) $row['region']), $needle),
            ));
        }

        if ($this->sortColumn !== null) {
            $col = $this->sortColumn;
            $dir = $this->sortDirection === 'asc' ? 1 : -1;

            usort($rows, function (array $a, array $b) use ($col, $dir): int {
                $va = $a[$col] ?? null;
                $vb = $b[$col] ?? null;

                if ($va === null && $vb === null) {
                    return 0;
                }
                if ($va === null) {
                    return 1;
                }
                if ($vb === null) {
                    return -1;
                }

                return ($va <=> $vb) * $dir;
            });
        }

        return $rows;
    }

    public function render(): View
    {
        return view('livewire.show-statistic', [
            'ranges' => StoreAnalyticsService::RANGES,
            'dayTypes' => StoreAnalyticsService::DAY_TYPES,
            'mealPeriods' => StoreAnalyticsService::MEAL_PERIODS,
            'modes' => StoreAnalyticsService::LEADERBOARD_MODES,
        ]);
    }

    protected function syncTrendChart(): void
    {
        unset($this->dashboard, $this->filteredLeaderboard);
        $this->dispatch('analytics-trend-updated', trend: $this->dashboard['trend'] ?? []);
    }
}
