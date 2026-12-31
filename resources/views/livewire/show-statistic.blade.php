@php
    $dashboard = $this->dashboard;
    $hasData = $dashboard['has_data'] ?? false;
    $meta = $dashboard['meta'] ?? [];
    $kpis = $dashboard['kpis'] ?? [];
    $trend = $dashboard['trend'] ?? ['labels' => [], 'series' => [], 'metric' => 'wait_group', 'breakdown' => 'overall'];
    $hallOfFame = $this->hallOfFame;
    $hofYears = $this->hallOfFameYears;
    $rows = $this->filteredLeaderboard;
    $effectiveCompare = $meta['compare'] ?? false;

    $sparklinePath = static function (array $points, int $width = 84, int $height = 24): string {
        $count = count($points);
        if ($count < 2) {
            return '';
        }

        $min = min($points);
        $max = max($points);
        $span = $max - $min;
        $coords = [];

        foreach ($points as $idx => $val) {
            $x = round(($idx / ($count - 1)) * $width, 1);
            $y = $span > 0
                ? round($height - 3 - ((($val - $min) / $span) * ($height - 6)), 1)
                : round($height / 2, 1);
            $coords[] = "{$x},{$y}";
        }

        return implode(' ', $coords);
    };
@endphp

<div class="mx-auto max-w-7xl space-y-4 pb-8">
    {{-- Top Navigation Header --}}
    <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <a class="btn btn-ghost btn-circle btn-sm sm:btn-md" wire:navigate href="{{ route('tracker') }}" aria-label="返回首頁">
                <x-heroicon-o-arrow-uturn-left class="h-5 w-5" />
            </a>
            <div>
                <h1 class="text-lg font-bold tracking-tight sm:text-2xl">壽記數據分析</h1>
                @if($hasData)
                    <p class="text-xs text-base-content/60">
                        {{ $meta['current_start'] }} 至 {{ $meta['current_end'] }}
                        @if($effectiveCompare && $meta['previous_start'])
                            <span class="hidden sm:inline"> · 對比 {{ $meta['previous_start'] }} 至 {{ $meta['previous_end'] }}</span>
                        @endif
                        · {{ number_format($meta['samples_in_range']) }} 筆紀錄
                    </p>
                @endif
            </div>
        </div>

        <div class="flex items-center gap-2">
            <span wire:loading class="loading loading-spinner loading-sm text-primary"></span>
            @if($hasData)
                <span class="badge badge-ghost badge-sm hidden md:inline-flex">
                    已結算歷史：{{ $meta['earliest_date'] }} ~ {{ $meta['latest_date'] }}
                </span>
            @endif
            <x-theme-switcher />
        </div>
    </div>

    {{-- GA-Style Filter Bar --}}
    <div class="card border border-base-300/70 bg-base-100 shadow-sm">
        <div class="card-body gap-3 p-3 sm:p-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                {{-- Date Range Pills --}}
                <div class="join flex-wrap" role="group" aria-label="日期範圍">
                    @foreach($ranges as $key => $info)
                        <button
                            type="button"
                            wire:click="setRange('{{ $key }}')"
                            class="btn join-item btn-xs sm:btn-sm {{ $range === $key ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                        >
                            {{ $info['label'] }}
                        </button>
                    @endforeach
                </div>

                {{-- Compare Toggle --}}
                <label class="label cursor-pointer gap-2 p-0 {{ $range === 'all' ? 'opacity-40' : '' }}">
                    <span class="label-text text-xs font-medium">上期對比</span>
                    <input
                        type="checkbox"
                        class="toggle toggle-primary toggle-sm"
                        wire:model.live="compare"
                        @disabled($range === 'all')
                    />
                </label>
            </div>

            {{-- Dimension Filters --}}
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                <label class="select select-sm w-full">
                    <span class="label text-xs">地區</span>
                    <select wire:model.live="region" aria-label="地區篩選">
                        <option value="all">全港分店</option>
                        @foreach($this->regions as $regionOption)
                            <option value="{{ $regionOption }}">{{ $regionOption }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="select select-sm w-full">
                    <span class="label text-xs">日子</span>
                    <select wire:model.live="dayType" aria-label="日子篩選">
                        @foreach($dayTypes as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="select select-sm w-full">
                    <span class="label text-xs">時段</span>
                    <select wire:model.live="mealPeriod" aria-label="時段篩選">
                        @foreach($mealPeriods as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            @if($mealPeriod !== 'all')
                <p class="text-[11px] text-base-content/55">
                    註：時段篩選適用於平均輪候組數、平均輪候時間及走勢圖；最高組數、≤15 分鐘入座率及晚市停飛維持全日統計。
                </p>
            @endif
        </div>
    </div>

    @if(! $hasData)
        <div class="alert alert-info shadow-sm">
            <x-heroicon-o-information-circle class="h-5 w-5" />
            <span>暫時未有統計摘要數據。請先執行 <code>php artisan app:aggregate-store-stats --all</code> 進行歷史數據整理。</span>
        </div>
    @else
        {{-- KPI Scorecards --}}
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {{-- Avg Wait Group --}}
            @php $wgKpi = $kpis['avg_wait_group']; @endphp
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>平均輪候組數</span>
                        <x-heroicon-o-user-group class="h-4 w-4 text-primary" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">{{ number_format($wgKpi['value'], 1) }}</span>
                        <span class="text-xs text-base-content/60">組</span>
                        @if($effectiveCompare && $wgKpi['delta_pct'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $wgKpi['delta_pct'] > 0 ? 'badge-error badge-soft' : ($wgKpi['delta_pct'] < 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $wgKpi['delta_pct'] > 0 ? '+' : '' }}{{ $wgKpi['delta_pct'] }}%
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        期內單店最高 {{ number_format($wgKpi['peak_value']) }} 組
                    </p>
                </div>
            </div>

            {{-- Avg Wait Time --}}
            @php $wtKpi = $kpis['avg_wait_time']; @endphp
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>平均輪候時間</span>
                        <x-heroicon-o-clock class="h-4 w-4 text-secondary" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">{{ number_format($wtKpi['value'], 1) }}</span>
                        <span class="text-xs text-base-content/60">分鐘</span>
                        @if($effectiveCompare && $wtKpi['delta_pct'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $wtKpi['delta_pct'] > 0 ? 'badge-error badge-soft' : ($wtKpi['delta_pct'] < 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $wtKpi['delta_pct'] > 0 ? '+' : '' }}{{ $wtKpi['delta_pct'] }}%
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        ≤15 分鐘快速入座率 {{ $wtKpi['quick_wait_rate'] !== null ? $wtKpi['quick_wait_rate'].'%' : '—' }}
                    </p>
                </div>
            </div>

            {{-- Avg Cutoff --}}
            @php $cutoffKpi = $kpis['avg_cutoff']; @endphp
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>晚市平均停飛時間</span>
                        <x-heroicon-o-no-symbol class="h-4 w-4 text-warning" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">{{ $cutoffKpi['formatted'] ?? '—' }}</span>
                        @if($effectiveCompare && $cutoffKpi['delta_minutes'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $cutoffKpi['delta_minutes'] < 0 ? 'badge-error badge-soft' : ($cutoffKpi['delta_minutes'] > 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $cutoffKpi['delta_minutes'] < 0 ? '早 '.abs($cutoffKpi['delta_minutes']).'分' : ($cutoffKpi['delta_minutes'] > 0 ? '遲 '.$cutoffKpi['delta_minutes'].'分' : '持平') }}
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        20:00 前停飛比率 {{ $cutoffKpi['early_cutoff_rate'] !== null ? $cutoffKpi['early_cutoff_rate'].'%' : '—' }}
                    </p>
                </div>
            </div>

            {{-- Period Highlights --}}
            @php $highlights = $kpis['highlights']; @endphp
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body justify-center gap-1.5 p-4 text-xs">
                    <div class="flex items-center justify-between font-medium text-base-content/60">
                        <span>期內焦點分店</span>
                        <x-heroicon-o-sparkles class="h-4 w-4 text-accent" />
                    </div>
                    @if($highlights['busiest'])
                        <a wire:navigate href="{{ route('statistic.store', $highlights['busiest']['store_id']) }}" class="flex items-center justify-between gap-2 rounded px-1 py-0.5 hover:bg-base-200">
                            <span class="truncate"><span class="mr-1">🔥</span>{{ $highlights['busiest']['name'] }}</span>
                            <span class="shrink-0 font-semibold tabular-nums text-error">{{ $highlights['busiest']['avg_wait_group'] }} 組</span>
                        </a>
                    @endif
                    @if($highlights['easiest'])
                        <a wire:navigate href="{{ route('statistic.store', $highlights['easiest']['store_id']) }}" class="flex items-center justify-between gap-2 rounded px-1 py-0.5 hover:bg-base-200">
                            <span class="truncate"><span class="mr-1">⚡</span>{{ $highlights['easiest']['name'] }}</span>
                            <span class="shrink-0 font-semibold tabular-nums text-success">{{ $highlights['easiest']['avg_wait_time'] }} 分</span>
                        </a>
                    @endif
                    @if($highlights['rising'])
                        <a wire:navigate href="{{ route('statistic.store', $highlights['rising']['store_id']) }}" class="flex items-center justify-between gap-2 rounded px-1 py-0.5 hover:bg-base-200">
                            <span class="truncate"><span class="mr-1">📈</span>{{ $highlights['rising']['name'] }}</span>
                            <span class="shrink-0 font-semibold tabular-nums text-warning">{{ $highlights['rising']['delta_pct'] > 0 ? '+' : '' }}{{ $highlights['rising']['delta_pct'] }}%</span>
                        </a>
                    @endif
                </div>
            </div>
        </div>

        {{-- Main Trend Chart Card --}}
        <div class="card border border-base-300/70 bg-base-100 shadow-sm">
            <div class="card-body gap-3 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold sm:text-lg">輪候趨勢走勢圖</h2>
                        <p class="text-xs text-base-content/60">
                            按{{ match ($trend['granularity'] ?? 'day') { 'month' => '每月', 'week' => '每週', default => '每日' } }}統計
                            @if($trend['breakdown'] === 'region')
                                · 分區走勢對比
                            @elseif($effectiveCompare)
                                · 虛線為上期同星期對比
                            @endif
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="join">
                            <button
                                type="button"
                                wire:click="setTrendMetric('wait_group')"
                                class="btn join-item btn-xs {{ $trendMetric === 'wait_group' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                輪候組數
                            </button>
                            <button
                                type="button"
                                wire:click="setTrendMetric('wait_time')"
                                class="btn join-item btn-xs {{ $trendMetric === 'wait_time' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                輪候時間
                            </button>
                            <button
                                type="button"
                                wire:click="setTrendMetric('cutoff')"
                                class="btn join-item btn-xs {{ $trendMetric === 'cutoff' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                停飛時間
                            </button>
                        </div>

                        @if($region === 'all')
                            <div class="join">
                                <button
                                    type="button"
                                    wire:click="setTrendBreakdown('overall')"
                                    class="btn join-item btn-xs {{ $trendBreakdown === 'overall' ? 'btn-secondary' : 'btn-ghost border border-base-300' }}"
                                >
                                    全港整體
                                </button>
                                <button
                                    type="button"
                                    wire:click="setTrendBreakdown('region')"
                                    class="btn join-item btn-xs {{ $trendBreakdown === 'region' ? 'btn-secondary' : 'btn-ghost border border-base-300' }}"
                                >
                                    分區比較
                                </button>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Non-ignored JSON data island so browser Back always redraws latest filter state (M6) --}}
                <script type="application/json" id="overview-trend-payload">@json($trend)</script>

                <div
                    x-data="analyticsTrendChart()"
                    wire:ignore
                    class="min-h-[300px] w-full"
                >
                    <div x-ref="chart" class="w-full"></div>
                </div>
            </div>
        </div>

        {{-- Multi-Mode Branch Leaderboard --}}
        <div class="card border border-base-300/70 bg-base-100 shadow-sm">
            <div class="card-body gap-4 p-4">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-base font-bold sm:text-lg">全港分店排行榜</h2>
                            <span class="badge badge-neutral badge-sm tabular-nums">{{ count($rows) }} 間分店</span>
                        </div>
                        <p class="text-xs text-base-content/60">
                            {{ $modes[$mode]['description'] ?? '' }}
                        </p>
                    </div>

                    <label class="input input-sm flex w-full items-center gap-2 lg:w-64">
                        <x-heroicon-o-magnifying-glass class="h-4 w-4 text-base-content/50" />
                        <input
                            type="search"
                            wire:model.live.debounce.200ms="search"
                            placeholder="搜尋分店或地區…"
                            class="grow"
                        />
                    </label>
                </div>

                {{-- Leaderboard Mode Tabs --}}
                <div class="flex flex-wrap gap-1.5" role="tablist" aria-label="排行榜模式">
                    @foreach($modes as $modeKey => $modeMeta)
                        <button
                            type="button"
                            role="tab"
                            wire:click="setMode('{{ $modeKey }}')"
                            class="btn btn-xs sm:btn-sm {{ $mode === $modeKey ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                        >
                            @switch($modeKey)
                                @case('busiest') 🔥 @break
                                @case('fastest') ⚡ @break
                                @case('cutoff') 🚫 @break
                                @case('trending') 📈 @break
                                @case('efficiency') ⏱️ @break
                            @endswitch
                            {{ $modeMeta['label'] }}
                        </button>
                    @endforeach
                </div>

                {{-- Sortable Table --}}
                <div
                    class="overflow-x-auto"
                    x-data="{
                        tipOpen: false,
                        tipText: '',
                        tipX: 0,
                        tipY: 0,
                        tipAbove: true,
                        showTip(el) {
                            const text = el.dataset.tipText || '';
                            if (!text) return;
                            const rect = el.getBoundingClientRect();
                            const tipWidth = 256;
                            const clampedX = Math.max(12, Math.min(window.innerWidth - tipWidth - 12, rect.left + (rect.width / 2) - (tipWidth / 2)));
                            const showAbove = rect.top > 120;
                            this.tipText = text;
                            this.tipX = clampedX;
                            this.tipY = showAbove ? rect.top - 8 : rect.bottom + 8;
                            this.tipAbove = showAbove;
                            this.tipOpen = true;
                        },
                        hideTip() {
                            this.tipOpen = false;
                        }
                    }"
                    x-on:scroll.window="hideTip()"
                    x-on:scroll="hideTip()"
                >
                    <table class="table table-sm sm:table-md [&_td]:px-2 [&_th]:px-2 sm:[&_td]:px-4 sm:[&_th]:px-4">
                        <thead>
                            <tr class="whitespace-nowrap text-xs text-base-content/70">
                                <th class="w-12 sm:w-16">排名</th>
                                <th class="min-w-36 sm:min-w-44">分店</th>
                                <th class="{{ in_array($mode, ['cutoff', 'efficiency'], true) ? 'hidden sm:table-cell ' : '' }}text-right">
                                    <button type="button" wire:click="sortBy('avg_wait_group')" class="inline-flex items-center gap-1 hover:text-primary">
                                        平均組數
                                        @if($sortColumn === 'avg_wait_group')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="hidden text-right md:table-cell">
                                    <button type="button" wire:click="sortBy('peak_wait_group')" class="inline-flex items-center gap-1 hover:text-primary">
                                        最高組數
                                        @if($sortColumn === 'peak_wait_group')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="{{ $mode === 'cutoff' ? 'hidden sm:table-cell ' : '' }}text-right">
                                    <button type="button" wire:click="sortBy('avg_wait_time')" class="inline-flex items-center gap-1 hover:text-primary">
                                        平均等候
                                        @if($sortColumn === 'avg_wait_time')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="hidden text-right sm:table-cell">
                                    <button type="button" wire:click="sortBy('quick_wait_rate')" class="inline-flex items-center gap-1 hover:text-primary">
                                        ≤15分率
                                        @if($sortColumn === 'quick_wait_rate')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="{{ $mode === 'cutoff' ? '' : 'hidden sm:table-cell ' }}text-right">
                                    <button type="button" wire:click="sortBy('avg_cutoff_minutes')" class="inline-flex items-center gap-1 hover:text-primary">
                                        晚市停飛
                                        @if($sortColumn === 'avg_cutoff_minutes')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="{{ $mode === 'efficiency' ? '' : 'hidden lg:table-cell ' }}text-right">
                                    <button type="button" wire:click="sortBy('mins_per_group')" class="inline-flex items-center gap-1 hover:text-primary">
                                        每組分鐘
                                        @if($sortColumn === 'mins_per_group')
                                            <span>{{ $sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                </th>
                                <th class="hidden text-right xl:table-cell">走勢</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rows as $row)
                                @php
                                    $points = $sparklinePath($row['sparkline'] ?? []);
                                    $delta = $row['wait_group_delta_pct'];
                                    $rankChange = $row['rank_change'];
                                    $sparkColor = $delta !== null && $delta > 10 ? '#f87171' : ($delta !== null && $delta < -10 ? '#34d399' : '#38bdf8');
                                @endphp
                                <tr wire:key="leaderboard-store-{{ $row['store_id'] }}" class="hover:bg-base-200/60">
                                    <td class="whitespace-nowrap tabular-nums">
                                        <div class="flex items-center gap-1">
                                            <span class="font-bold {{ $row['rank'] <= 3 ? 'text-primary' : 'text-base-content/80' }}">
                                                {{ $row['rank'] }}
                                            </span>
                                            @if($effectiveCompare && $rankChange !== null && $rankChange > 0)
                                                <span class="text-[11px] font-semibold text-success" title="較上期上升 {{ $rankChange }} 位">▲{{ $rankChange }}</span>
                                            @elseif($effectiveCompare && $rankChange !== null && $rankChange < 0)
                                                <span class="text-[11px] font-semibold text-error" title="較上期下跌 {{ abs($rankChange) }} 位">▼{{ abs($rankChange) }}</span>
                                            @elseif($effectiveCompare && $rankChange === 0)
                                                <span class="text-[11px] text-base-content/40">—</span>
                                            @endif
                                        </div>
                                    </td>

                                    <td class="min-w-36 sm:min-w-44">
                                        <a wire:navigate href="{{ route('statistic.store', $row['store_id']) }}" class="group flex flex-col">
                                            <span class="font-medium leading-snug group-hover:text-primary group-hover:underline">
                                                {{ $row['name'] }}
                                            </span>
                                            <span class="whitespace-nowrap text-[11px] text-base-content/50">
                                                {{ $row['region'] }} · {{ $row['days_tracked'] }} 日數據
                                            </span>
                                        </a>
                                    </td>

                                    <td class="{{ in_array($mode, ['cutoff', 'efficiency'], true) ? 'hidden sm:table-cell ' : '' }}whitespace-nowrap text-right tabular-nums">
                                        @if($row['avg_wait_group'] !== null)
                                            <div class="font-semibold">{{ number_format($row['avg_wait_group'], 1) }}</div>
                                            @if($effectiveCompare && $delta !== null)
                                                <div class="text-[11px] font-medium {{ $delta > 0 ? 'text-error' : ($delta < 0 ? 'text-success' : 'text-base-content/50') }}">
                                                    {{ $delta > 0 ? '+' : '' }}{{ $delta }}%
                                                </div>
                                            @endif
                                        @else
                                            <span class="text-base-content/40">—</span>
                                        @endif
                                    </td>

                                    <td class="hidden whitespace-nowrap text-right tabular-nums md:table-cell">
                                        {{ number_format($row['peak_wait_group']) }}
                                    </td>

                                    <td class="{{ $mode === 'cutoff' ? 'hidden sm:table-cell ' : '' }}whitespace-nowrap text-right tabular-nums">
                                        @if($row['avg_wait_time'] !== null)
                                            <div class="font-medium">{{ number_format($row['avg_wait_time'], 1) }} 分</div>
                                        @else
                                            <span class="text-base-content/40">—</span>
                                        @endif
                                    </td>

                                    <td class="hidden whitespace-nowrap text-right tabular-nums sm:table-cell">
                                        @if($row['quick_wait_rate'] !== null)
                                            <span class="badge badge-sm badge-soft {{ $row['quick_wait_rate'] >= 60 ? 'badge-success' : ($row['quick_wait_rate'] >= 30 ? 'badge-warning' : 'badge-error') }}">
                                                {{ $row['quick_wait_rate'] }}%
                                            </span>
                                        @else
                                            <span class="text-base-content/40">—</span>
                                        @endif
                                    </td>

                                    <td class="{{ $mode === 'cutoff' ? '' : 'hidden sm:table-cell ' }}whitespace-nowrap text-right tabular-nums">
                                        @if($row['avg_cutoff_formatted'])
                                            <div class="flex items-center justify-end gap-1 font-medium">
                                                <span>{{ $row['avg_cutoff_formatted'] }}</span>
                                                @if($row['cutoff_low_sample'])
                                                    @php
                                                        $minCutoffSample = $meta['min_cutoff_sample'] ?? 5;
                                                        $rateLabel = $row['cutoff_frequency_rate'] !== null ? $row['cutoff_frequency_rate'].'%' : '—';
                                                        $lowSampleTip = "期內只有 {$row['evening_cutoff_days']} 日晚市停飛（停飛率 {$rateLabel}），未達最低門檻（最少 {$minCutoffSample} 日及停飛率 10%），平均停飛時間僅供參考，並會排於達標分店之後。";
                                                    @endphp
                                                    <button
                                                        type="button"
                                                        class="badge badge-ghost badge-xs cursor-help gap-0.5"
                                                        data-tip-text="{{ $lowSampleTip }}"
                                                        aria-label="{{ $lowSampleTip }}"
                                                        x-on:mouseenter="showTip($el)"
                                                        x-on:mouseleave="hideTip()"
                                                        x-on:focus="showTip($el)"
                                                        x-on:blur="hideTip()"
                                                        x-on:click.stop="tipOpen && tipText === $el.dataset.tipText ? hideTip() : showTip($el)"
                                                    >
                                                        樣本不足
                                                        <x-heroicon-o-information-circle class="h-3 w-3 opacity-70" />
                                                    </button>
                                                @endif
                                            </div>
                                            <div class="text-[11px] text-base-content/50">
                                                停飛率 {{ $row['cutoff_frequency_rate'] !== null ? $row['cutoff_frequency_rate'].'%' : '—' }} ({{ $row['evening_cutoff_days'] }}日)
                                            </div>
                                        @else
                                            <span class="text-base-content/40">—</span>
                                        @endif
                                    </td>

                                    <td class="{{ $mode === 'efficiency' ? '' : 'hidden lg:table-cell ' }}whitespace-nowrap text-right tabular-nums">
                                        @if($row['mins_per_group'] !== null)
                                            {{ number_format($row['mins_per_group'], 2) }}
                                        @else
                                            <span class="text-base-content/40">—</span>
                                        @endif
                                    </td>

                                    <td class="hidden text-right xl:table-cell">
                                        @if($points !== '')
                                            <svg viewBox="0 0 84 24" class="ml-auto h-6 w-21 overflow-visible" aria-hidden="true">
                                                <polyline
                                                    fill="none"
                                                    stroke="{{ $sparkColor }}"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    points="{{ $points }}"
                                                />
                                            </svg>
                                        @else
                                            <span class="text-xs text-base-content/40">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="py-8 text-center text-sm text-base-content/60">
                                        找不到符合條件的分店數據
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>

                    <template x-teleport="body">
                        <div
                            x-show="tipOpen"
                            x-transition.opacity.duration.150ms
                            x-cloak
                            x-on:click.outside="hideTip()"
                            role="tooltip"
                            class="pointer-events-none fixed z-50 w-64 rounded-lg bg-neutral px-3 py-2 text-xs leading-relaxed text-neutral-content shadow-lg"
                            x-bind:style="`left: ${tipX}px; top: ${tipY}px; transform: ${tipAbove ? 'translateY(-100%)' : 'translateY(0)'};`"
                            x-text="tipText"
                        ></div>
                    </template>
                </div>
            </div>
        </div>

        {{-- Hall of Fame (Filterable by Year) --}}
        @if($hallOfFame)
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold sm:text-lg">
                                🏆 歷史之最 ({{ $hofYear === 'all' ? '全期紀錄' : $hofYear.' 年紀錄' }})
                            </h2>
                            <p class="text-xs text-base-content/60 tabular-nums">
                                累計 {{ number_format($hallOfFame['total_samples']) }} 筆營業紀錄 · {{ number_format($hallOfFame['total_daily_rows']) }} 店日
                            </p>
                        </div>

                        @if(count($hofYears) > 1)
                            <div class="join flex-wrap" role="group" aria-label="歷史之最年份篩選">
                                <button
                                    type="button"
                                    wire:click="setHofYear('all')"
                                    class="btn join-item btn-xs {{ $hofYear === 'all' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                                >
                                    全部
                                </button>
                                @foreach($hofYears as $yearOption)
                                    <button
                                        type="button"
                                        wire:click="setHofYear('{{ $yearOption }}')"
                                        class="btn join-item btn-xs tabular-nums {{ $hofYear === (string) $yearOption ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                                    >
                                        {{ $yearOption }}
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @if($hallOfFame['highest_wait_group'])
                            <a wire:navigate href="{{ route('statistic.store', $hallOfFame['highest_wait_group']['store_id']) }}" class="rounded-box border border-base-300/70 bg-base-200/40 p-3 transition hover:border-primary/50">
                                <div class="text-xs text-base-content/60">最高排隊組數</div>
                                <div class="mt-1 text-xl font-bold tabular-nums text-error">{{ number_format($hallOfFame['highest_wait_group']['value']) }} 組</div>
                                <div class="mt-0.5 text-xs font-medium">{{ $hallOfFame['highest_wait_group']['store_name'] }}</div>
                                <div class="text-[11px] text-base-content/50 tabular-nums">
                                    {{ $hallOfFame['highest_wait_group']['stat_date'] }}
                                    @if($hallOfFame['highest_wait_group']['peak_hour'] !== null)
                                        {{ sprintf('%02d:00', $hallOfFame['highest_wait_group']['peak_hour']) }}
                                    @endif
                                </div>
                            </a>
                        @endif

                        @if($hallOfFame['highest_wait_time'])
                            <a wire:navigate href="{{ route('statistic.store', $hallOfFame['highest_wait_time']['store_id']) }}" class="rounded-box border border-base-300/70 bg-base-200/40 p-3 transition hover:border-primary/50">
                                <div class="text-xs text-base-content/60">最長輪候時間</div>
                                <div class="mt-1 text-xl font-bold tabular-nums text-warning">{{ number_format($hallOfFame['highest_wait_time']['value']) }} 分鐘</div>
                                <div class="mt-0.5 text-xs font-medium">{{ $hallOfFame['highest_wait_time']['store_name'] }}</div>
                                <div class="text-[11px] text-base-content/50 tabular-nums">{{ $hallOfFame['highest_wait_time']['stat_date'] }}</div>
                            </a>
                        @endif

                        @if($hallOfFame['busiest_day'])
                            <div class="rounded-box border border-base-300/70 bg-base-200/40 p-3">
                                <div class="text-xs text-base-content/60">全港最爆單日</div>
                                <div class="mt-1 text-xl font-bold tabular-nums text-primary">{{ $hallOfFame['busiest_day']['stat_date'] }}</div>
                                <div class="mt-0.5 text-xs font-medium tabular-nums">全港平均 {{ $hallOfFame['busiest_day']['avg_wait_group'] }} 組</div>
                                <div class="text-[11px] text-base-content/50 tabular-nums">當日單店最高 {{ number_format($hallOfFame['busiest_day']['peak_wait_group']) }} 組</div>
                            </div>
                        @endif

                        @if($hallOfFame['earliest_cutoff'])
                            <a wire:navigate href="{{ route('statistic.store', $hallOfFame['earliest_cutoff']['store_id']) }}" class="rounded-box border border-base-300/70 bg-base-200/40 p-3 transition hover:border-primary/50">
                                <div class="text-xs text-base-content/60">晚市最早停飛紀錄</div>
                                <div class="mt-1 text-xl font-bold tabular-nums text-secondary">{{ $hallOfFame['earliest_cutoff']['cutoff_formatted'] }}</div>
                                <div class="mt-0.5 text-xs font-medium">{{ $hallOfFame['earliest_cutoff']['store_name'] }}</div>
                                <div class="text-[11px] text-base-content/50 tabular-nums">{{ $hallOfFame['earliest_cutoff']['stat_date'] }}</div>
                            </a>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>

<x-apexcharts-assets />

@script
<script>
    Alpine.data('analyticsTrendChart', () => {
        let chart = null;

        const escapeHtml = (str) => String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');

        const readPayload = () => {
            const el = document.getElementById('overview-trend-payload');
            if (!el) return {};
            try {
                return JSON.parse(el.textContent || '{}');
            } catch {
                return {};
            }
        };

        const formatMinutes = (val) => {
            if (val === null || val === undefined || Number.isNaN(Number(val))) {
                return '—';
            }
            const rounded = Math.round(Number(val));
            const h = String(Math.floor(rounded / 60)).padStart(2, '0');
            const m = String(rounded % 60).padStart(2, '0');
            return `${h}:${m}`;
        };

        const buildOptions = (trend) => {
            const isDark = document.documentElement.classList.contains('dark');
            const textColor = isDark ? '#a6adbb' : '#4b5563';
            const gridColor = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.08)';
            const isCutoff = trend.metric === 'cutoff';
            const isRegion = trend.breakdown === 'region';
            const safeSeries = (trend.series || []).map((s) => ({
                ...s,
                name: escapeHtml(s.name),
            }));
            const seriesCount = safeSeries.length;

            const colors = isRegion
                ? ['#ef4444', '#0ea5e9', '#10b981']
                : ['#0ea5e9', '#94a3b8'];

            const dashArray = !isRegion && seriesCount > 1 ? [0, 5] : [0];
            const strokeWidth = !isRegion && seriesCount > 1 ? [2.5, 2] : [2.5];
            const unitSuffix = trend.metric === 'wait_time' ? ' 分鐘' : ' 組';

            return {
                chart: {
                    type: isRegion ? 'line' : 'area',
                    height: 300,
                    toolbar: { show: false },
                    zoom: { enabled: false },
                    fontFamily: 'inherit',
                    background: 'transparent',
                },
                series: safeSeries,
                xaxis: {
                    categories: trend.labels || [],
                    labels: {
                        style: { colors: textColor, fontSize: '11px' },
                        rotate: -30,
                        hideOverlappingLabels: true,
                    },
                    axisBorder: { show: false },
                    axisTicks: { show: false },
                },
                yaxis: {
                    labels: {
                        style: { colors: textColor, fontSize: '11px' },
                        formatter: (val) => isCutoff ? formatMinutes(val) : Math.round(val),
                    },
                },
                colors,
                stroke: {
                    curve: 'smooth',
                    width: strokeWidth,
                    dashArray,
                },
                fill: isRegion
                    ? { type: 'solid', opacity: 1 }
                    : {
                        type: 'gradient',
                        gradient: {
                            shadeIntensity: 1,
                            opacityFrom: 0.35,
                            opacityTo: 0.02,
                            stops: [0, 95, 100],
                        },
                    },
                dataLabels: { enabled: false },
                grid: {
                    borderColor: gridColor,
                    strokeDashArray: 3,
                },
                legend: {
                    position: 'top',
                    horizontalAlign: 'right',
                    labels: { colors: textColor },
                },
                tooltip: {
                    theme: isDark ? 'dark' : 'light',
                    y: {
                        formatter: (val) => {
                            if (val === null || val === undefined) {
                                return '無數據';
                            }
                            return isCutoff ? formatMinutes(val) : `${Number(val).toFixed(1)}${unitSuffix}`;
                        },
                    },
                },
                noData: {
                    text: '此篩選條件未有趨勢數據',
                    style: { color: textColor },
                },
            };
        };

        let latestTrend = {};

        return {
            init() {
                latestTrend = readPayload();
                this.renderChart(latestTrend);

                $wire.on('analytics-trend-updated', ({ trend }) => {
                    latestTrend = trend || {};
                    this.renderChart(latestTrend);
                });

                this._onThemeChanged = () => {
                    this.renderChart(latestTrend);
                };
                window.addEventListener('theme-changed', this._onThemeChanged);
            },

            renderChart(trend) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') {
                    return;
                }

                if (chart) {
                    chart.destroy();
                    chart = null;
                }

                chart = new ApexCharts(this.$refs.chart, buildOptions(trend || {}));
                chart.render();
            },

            destroy() {
                if (this._onThemeChanged) {
                    window.removeEventListener('theme-changed', this._onThemeChanged);
                }
                if (chart) {
                    chart.destroy();
                    chart = null;
                }
            },
        };
    });
</script>
@endscript
