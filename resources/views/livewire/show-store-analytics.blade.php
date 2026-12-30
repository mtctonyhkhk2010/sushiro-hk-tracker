@php
    $data = $this->analytics;
    $hasData = $data['has_data'] ?? false;
    $meta = $data['meta'] ?? [];
    $summary = $data['summary'] ?? [];
    $comparison = $data['comparison_summary'] ?? null;
    $bestTimes = $data['best_times'] ?? null;
    $heatmap = $data['heatmap'] ?? ['metric' => 'wait_group', 'series' => [], 'max_value' => 0];
    $trend = $data['trend'] ?? ['labels' => [], 'series' => [], 'metric' => 'wait_group', 'granularity' => 'day'];
    $hourlyCurve = $data['hourly_curve'] ?? ['labels' => [], 'series' => []];
    $rankHistory = $data['rank_history'] ?? ['labels' => [], 'series' => [], 'max_rank' => 46];
    $cutoffHistory = $data['cutoff_history'] ?? ['labels' => [], 'series' => [], 'earliest_ever' => null];
    $isHeadToHead = ($meta['compare_type'] ?? 'hk_avg') === 'store';
    $compareLabel = $meta['compare_label'] ?? '全港平均';
    $chartPayloads = [
        'heatmap' => $heatmap,
        'trend' => $trend,
        'hourly_curve' => $hourlyCurve,
        'rank_history' => $rankHistory,
        'cutoff_history' => $cutoffHistory,
    ];
@endphp

<div class="mx-auto max-w-7xl space-y-4 pb-8">
    {{-- Top Navigation Header --}}
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <a class="btn btn-ghost btn-circle btn-sm sm:btn-md" wire:navigate href="{{ route('statistic.index') }}" aria-label="返回排行榜">
                <x-heroicon-o-arrow-uturn-left class="h-5 w-5" />
            </a>
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-lg font-bold tracking-tight sm:text-2xl">{{ $store->name }}</h1>
                    <span class="badge badge-neutral badge-sm">{{ $store->region }}</span>
                </div>
                @if($hasData)
                    <p class="text-xs text-base-content/60">
                        {{ $meta['current_start'] }} 至 {{ $meta['current_end'] }}
                        · {{ number_format($meta['samples_in_range']) }} 筆紀錄
                        · 對比 {{ $compareLabel }}
                    </p>
                @endif
            </div>
        </div>

        <div class="flex items-center gap-2">
            <span wire:loading class="loading loading-spinner loading-sm text-primary"></span>
            <a class="btn btn-outline btn-xs sm:btn-sm gap-1" wire:navigate href="{{ route('store.show', $store) }}">
                <x-heroicon-o-queue-list class="h-4 w-4" />
                即時排隊
            </a>
            <x-theme-switcher />
        </div>
    </div>

    {{-- Controls Bar --}}
    <div class="card border border-base-300/70 bg-base-100 shadow-sm">
        <div class="card-body gap-3 p-3 sm:p-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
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

                @if($hasData)
                    <span class="badge badge-ghost badge-sm hidden md:inline-flex tabular-nums">
                        收錄歷史：{{ $meta['earliest_date'] }} ~ {{ $meta['latest_date'] }}
                    </span>
                @endif
            </div>

            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                {{-- Branch Switcher --}}
                <label class="select select-sm w-full">
                    <span class="label text-xs">分店</span>
                    <select
                        aria-label="切換分店"
                        x-on:change="$wire.switchStore(Number($event.target.value))"
                    >
                        @foreach($this->storeOptions as $option)
                            <option value="{{ $option['id'] }}" @selected($option['id'] === $store->id)>
                                [{{ $option['region'] }}] {{ $option['name'] }}
                            </option>
                        @endforeach
                    </select>
                </label>

                {{-- Day Type --}}
                <label class="select select-sm w-full">
                    <span class="label text-xs">日子</span>
                    <select wire:model.live="dayType" aria-label="日子篩選">
                        @foreach($dayTypes as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                {{-- Benchmark / Head-to-Head Compare --}}
                <label class="select select-sm w-full">
                    <span class="label text-xs">對比</span>
                    <select wire:model.live="compareTarget" aria-label="選擇對比對象">
                        <option value="hk_avg">全港平均</option>
                        <option value="region_avg">{{ $store->region }}平均</option>
                        <optgroup label="分店單挑對比">
                            @foreach($this->storeOptions as $option)
                                @if($option['id'] !== $store->id)
                                    <option value="store:{{ $option['id'] }}">
                                        vs {{ $option['name'] }} ({{ $option['region'] }})
                                    </option>
                                @endif
                            @endforeach
                        </optgroup>
                    </select>
                </label>
            </div>
        </div>
    </div>

    @if(! $hasData)
        <div class="alert alert-info shadow-sm">
            <x-heroicon-o-information-circle class="h-5 w-5" />
            <span>此分店暫時未有足夠的歷史統計數據。</span>
        </div>
    @else
        {{-- Non-ignored JSON data island so browser Back always redraws latest filter state (M6) --}}
        <script type="application/json" id="branch-analytics-payload">@json($chartPayloads)</script>

        {{-- Branch KPI Scorecards --}}
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {{-- Avg Wait Group --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>平均輪候組數</span>
                        <x-heroicon-o-user-group class="h-4 w-4 text-primary" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">
                            {{ $summary['avg_wait_group'] !== null ? number_format($summary['avg_wait_group'], 1) : '—' }}
                        </span>
                        @if($summary['avg_wait_group'] !== null)
                            <span class="text-xs text-base-content/60">組</span>
                        @endif
                        @if($comparison && $comparison['wait_group_diff_pct'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $comparison['wait_group_diff_pct'] > 0 ? 'badge-error badge-soft' : ($comparison['wait_group_diff_pct'] < 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $comparison['wait_group_diff_pct'] > 0 ? '+' : '' }}{{ $comparison['wait_group_diff_pct'] }}%
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        期內最高 {{ $summary['peak_wait_group'] !== null ? number_format($summary['peak_wait_group']).' 組' : '—' }}
                        · {{ $compareLabel }} {{ $comparison['avg_wait_group'] !== null ? number_format($comparison['avg_wait_group'], 1).' 組' : '—' }}
                    </p>
                </div>
            </div>

            {{-- Avg Wait Time --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>平均輪候時間</span>
                        <x-heroicon-o-clock class="h-4 w-4 text-secondary" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">
                            {{ $summary['avg_wait_time'] !== null ? number_format($summary['avg_wait_time'], 1) : '—' }}
                        </span>
                        @if($summary['avg_wait_time'] !== null)
                            <span class="text-xs text-base-content/60">分鐘</span>
                        @endif
                        @if($comparison && $comparison['wait_time_diff_pct'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $comparison['wait_time_diff_pct'] > 0 ? 'badge-error badge-soft' : ($comparison['wait_time_diff_pct'] < 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $comparison['wait_time_diff_pct'] > 0 ? '+' : '' }}{{ $comparison['wait_time_diff_pct'] }}%
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        ≤15分入座率 {{ $summary['quick_wait_rate'] !== null ? $summary['quick_wait_rate'].'%' : '—' }}
                        @if($summary['mins_per_group'] !== null)
                            · {{ number_format($summary['mins_per_group'], 2) }} 分/組
                        @endif
                    </p>
                </div>
            </div>

            {{-- HK Rank --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>期內全港人氣排名</span>
                        <x-heroicon-o-trophy class="h-4 w-4 text-accent" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">
                            {{ $summary['current_rank'] !== null ? '#'.$summary['current_rank'] : '—' }}
                        </span>
                        <span class="text-xs text-base-content/60 tabular-nums">/ {{ $summary['total_ranked_stores'] }} 間</span>
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        @if($summary['best_monthly_rank'] !== null)
                            歷史最高月排 #{{ $summary['best_monthly_rank'] }} ({{ $summary['best_monthly_rank_month'] }})
                        @else
                            需滿 15 日方計入月度排名
                        @endif
                    </p>
                </div>
            </div>

            {{-- Evening Cutoff --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between text-xs font-medium text-base-content/60">
                        <span>晚市平均停飛時間</span>
                        <x-heroicon-o-no-symbol class="h-4 w-4 text-warning" />
                    </div>
                    <div class="flex items-baseline gap-2">
                        <span class="text-2xl font-bold tabular-nums sm:text-3xl">{{ $summary['avg_cutoff_formatted'] ?? '—' }}</span>
                        @if($comparison && $comparison['cutoff_diff_minutes'] !== null)
                            <span class="badge badge-xs font-semibold tabular-nums {{ $comparison['cutoff_diff_minutes'] < 0 ? 'badge-error badge-soft' : ($comparison['cutoff_diff_minutes'] > 0 ? 'badge-success badge-soft' : 'badge-ghost') }}">
                                {{ $comparison['cutoff_diff_minutes'] < 0 ? '早 '.abs($comparison['cutoff_diff_minutes']).'分' : ($comparison['cutoff_diff_minutes'] > 0 ? '遲 '.$comparison['cutoff_diff_minutes'].'分' : '相同') }}
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-base-content/60 tabular-nums">
                        平日 {{ $summary['weekday_cutoff_formatted'] ?? '—' }} · 週末 {{ $summary['weekend_cutoff_formatted'] ?? '—' }} · 停飛率 {{ $summary['cutoff_frequency_rate'] !== null ? $summary['cutoff_frequency_rate'].'%' : '—' }}
                    </p>
                </div>
            </div>
        </div>

        {{-- Best Time to Visit Strategy Card --}}
        @if($bestTimes)
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-1">
                        <h2 class="text-base font-bold sm:text-lg">🧭 最佳排隊攻略</h2>
                        <span class="text-xs text-base-content/60">
                            按「{{ $dayTypes[$dayType] ?? '全部日子' }}」計算 · 已排除開舖首小時及停飛後時段
                        </span>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="rounded-box border border-success/30 bg-success/5 p-3">
                            <div class="text-xs font-medium text-success">🟢 最易入座時段</div>
                            <div class="mt-1 text-lg font-bold tabular-nums">
                                {{ $bestTimes['quietest_overall']['day_label'] }} {{ $bestTimes['quietest_overall']['hour'] }}
                            </div>
                            <div class="text-xs text-base-content/70 tabular-nums">
                                平均 {{ $bestTimes['quietest_overall']['avg_wait_group'] }} 組 · 約 {{ $bestTimes['quietest_overall']['avg_wait_time'] }} 分鐘
                            </div>
                        </div>

                        <div class="rounded-box border border-error/30 bg-error/5 p-3">
                            <div class="text-xs font-medium text-error">🔴 最爆時段</div>
                            <div class="mt-1 text-lg font-bold tabular-nums">
                                {{ $bestTimes['busiest_overall']['day_label'] }} {{ $bestTimes['busiest_overall']['hour'] }}
                            </div>
                            <div class="text-xs text-base-content/70 tabular-nums">
                                平均 {{ $bestTimes['busiest_overall']['avg_wait_group'] }} 組 · 約 {{ $bestTimes['busiest_overall']['avg_wait_time'] }} 分鐘
                            </div>
                        </div>

                        @if($bestTimes['quietest_lunch'])
                            <div class="rounded-box border border-base-300/70 bg-base-200/40 p-3">
                                <div class="text-xs font-medium text-base-content/70">🍱 午市較少人時段</div>
                                <div class="mt-1 text-lg font-bold tabular-nums">{{ $bestTimes['quietest_lunch']['hour'] }}</div>
                                <div class="text-xs text-base-content/70 tabular-nums">
                                    平均 {{ $bestTimes['quietest_lunch']['avg_wait_group'] }} 組 · 約 {{ $bestTimes['quietest_lunch']['avg_wait_time'] }} 分鐘
                                </div>
                            </div>
                        @endif

                        @if($bestTimes['weekend_cutoff_advice'])
                            <div class="rounded-box border border-warning/30 bg-warning/5 p-3">
                                <div class="text-xs font-medium text-warning">⚠️ 週末拎飛提醒</div>
                                <div class="mt-1 text-lg font-bold tabular-nums">
                                    建議 {{ $bestTimes['weekend_cutoff_advice']['suggested_arrival'] }} 前
                                </div>
                                <div class="text-xs text-base-content/70 tabular-nums">
                                    週末平均 {{ $bestTimes['weekend_cutoff_advice']['avg_cutoff'] }} 停飛
                                </div>
                            </div>
                        @elseif($bestTimes['quietest_dinner'])
                            <div class="rounded-box border border-base-300/70 bg-base-200/40 p-3">
                                <div class="text-xs font-medium text-base-content/70">🍣 晚市較少人時段</div>
                                <div class="mt-1 text-lg font-bold tabular-nums">{{ $bestTimes['quietest_dinner']['hour'] }}</div>
                                <div class="text-xs text-base-content/70 tabular-nums">
                                    平均 {{ $bestTimes['quietest_dinner']['avg_wait_group'] }} 組 · 約 {{ $bestTimes['quietest_dinner']['avg_wait_time'] }} 分鐘
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        {{-- Head-to-Head Comparison Summary Table --}}
        @if($isHeadToHead && $comparison)
            <div class="card border border-primary/40 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-base font-bold sm:text-lg">
                            ⚔️ 分店單挑對比：{{ $store->name }} vs {{ $comparison['label'] }}
                        </h2>
                        <a
                            wire:navigate
                            href="{{ route('statistic.store', $meta['compare_store']['id']) }}"
                            class="btn btn-ghost btn-xs text-primary"
                        >
                            查看 {{ $comparison['label'] }} 詳情 →
                        </a>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="table table-sm">
                            <thead>
                                <tr class="text-xs text-base-content/70">
                                    <th>指標</th>
                                    <th class="text-right">{{ $store->name }}</th>
                                    <th class="text-right">{{ $comparison['label'] }}</th>
                                    <th class="text-right">差距</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr>
                                    <td>期內全港排名</td>
                                    <td class="text-right font-semibold">{{ $summary['current_rank'] ? '#'.$summary['current_rank'] : '—' }}</td>
                                    <td class="text-right font-semibold">{{ $comparison['current_rank'] ? '#'.$comparison['current_rank'] : '—' }}</td>
                                    <td class="text-right text-xs text-base-content/60">
                                        @if($summary['current_rank'] && $comparison['current_rank'])
                                            {{ $summary['current_rank'] < $comparison['current_rank'] ? '高 '.($comparison['current_rank'] - $summary['current_rank']).' 位' : ($summary['current_rank'] > $comparison['current_rank'] ? '低 '.($summary['current_rank'] - $comparison['current_rank']).' 位' : '同位') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td>平均輪候組數</td>
                                    <td class="text-right font-semibold">{{ $summary['avg_wait_group'] !== null ? number_format($summary['avg_wait_group'], 1).' 組' : '—' }}</td>
                                    <td class="text-right">{{ $comparison['avg_wait_group'] !== null ? number_format($comparison['avg_wait_group'], 1).' 組' : '—' }}</td>
                                    <td class="text-right text-xs {{ ($comparison['wait_group_diff_pct'] ?? 0) > 0 ? 'text-error' : 'text-success' }}">
                                        {{ $comparison['wait_group_diff_pct'] !== null ? ($comparison['wait_group_diff_pct'] > 0 ? '+' : '').$comparison['wait_group_diff_pct'].'%' : '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td>期內最高組數</td>
                                    <td class="text-right font-semibold">{{ $summary['peak_wait_group'] !== null ? number_format($summary['peak_wait_group']).' 組' : '—' }}</td>
                                    <td class="text-right">{{ $comparison['peak_wait_group'] !== null ? number_format($comparison['peak_wait_group']).' 組' : '—' }}</td>
                                    <td class="text-right text-xs text-base-content/60">
                                        @if($summary['peak_wait_group'] !== null && $comparison['peak_wait_group'] !== null)
                                            @php $peakDiff = $summary['peak_wait_group'] - $comparison['peak_wait_group']; @endphp
                                            {{ $peakDiff > 0 ? '+' : '' }}{{ $peakDiff }} 組
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td>平均輪候時間</td>
                                    <td class="text-right font-semibold">{{ $summary['avg_wait_time'] !== null ? number_format($summary['avg_wait_time'], 1).' 分' : '—' }}</td>
                                    <td class="text-right">{{ $comparison['avg_wait_time'] !== null ? number_format($comparison['avg_wait_time'], 1).' 分' : '—' }}</td>
                                    <td class="text-right text-xs {{ ($comparison['wait_time_diff_pct'] ?? 0) > 0 ? 'text-error' : 'text-success' }}">
                                        {{ $comparison['wait_time_diff_pct'] !== null ? ($comparison['wait_time_diff_pct'] > 0 ? '+' : '').$comparison['wait_time_diff_pct'].'%' : '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td>≤15 分鐘入座率</td>
                                    <td class="text-right font-semibold">{{ $summary['quick_wait_rate'] !== null ? $summary['quick_wait_rate'].'%' : '—' }}</td>
                                    <td class="text-right">{{ $comparison['quick_wait_rate'] !== null ? $comparison['quick_wait_rate'].'%' : '—' }}</td>
                                    <td class="text-right text-xs text-base-content/60">
                                        @if($summary['quick_wait_rate'] !== null && $comparison['quick_wait_rate'] !== null)
                                            @php $qrDiff = round($summary['quick_wait_rate'] - $comparison['quick_wait_rate'], 1); @endphp
                                            {{ $qrDiff > 0 ? '+' : '' }}{{ $qrDiff }}%
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td>晚市平均停飛</td>
                                    <td class="text-right font-semibold">{{ $summary['avg_cutoff_formatted'] ?? '—' }}</td>
                                    <td class="text-right">{{ $comparison['avg_cutoff_formatted'] ?? '—' }}</td>
                                    <td class="text-right text-xs {{ ($comparison['cutoff_diff_minutes'] ?? 0) < 0 ? 'text-error' : 'text-success' }}">
                                        @if($comparison['cutoff_diff_minutes'] !== null)
                                            {{ $comparison['cutoff_diff_minutes'] < 0 ? '早 '.abs($comparison['cutoff_diff_minutes']).' 分' : ($comparison['cutoff_diff_minutes'] > 0 ? '遲 '.$comparison['cutoff_diff_minutes'].' 分' : '相同') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td>翻枱效率 (分/組)</td>
                                    <td class="text-right font-semibold">{{ $summary['mins_per_group'] !== null ? number_format($summary['mins_per_group'], 2) : '—' }}</td>
                                    <td class="text-right">{{ $comparison['mins_per_group'] !== null ? number_format($comparison['mins_per_group'], 2) : '—' }}</td>
                                    <td class="text-right text-xs text-base-content/60">愈低愈快</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        {{-- 7x11 Crowd Heatmap --}}
        <div class="card border border-base-300/70 bg-base-100 shadow-sm">
            <div class="card-body gap-3 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold sm:text-lg">全週 7 日 × 時段人流熱力圖</h2>
                        <p class="text-xs text-base-content/60">
                            固定顯示星期一至日全週對照（11:00 – 21:00，不含休息日）
                        </p>
                    </div>

                    <div class="join">
                        <button
                            type="button"
                            wire:click="setHeatmapMetric('wait_group')"
                            class="btn join-item btn-xs {{ $heatmapMetric === 'wait_group' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                        >
                            輪候組數
                        </button>
                        <button
                            type="button"
                            wire:click="setHeatmapMetric('wait_time')"
                            class="btn join-item btn-xs {{ $heatmapMetric === 'wait_time' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                        >
                            輪候分鐘
                        </button>
                    </div>
                </div>

                <div
                    x-data="branchHeatmapChart()"
                    wire:ignore
                    class="min-h-[300px] w-full"
                >
                    <div x-ref="chart" class="w-full"></div>
                </div>
            </div>
        </div>

        {{-- Historical Trend + Hourly Curve Grid --}}
        <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
            {{-- Historical Trend Chart (2 cols on xl) --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm xl:col-span-2">
                <div class="card-body gap-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold sm:text-lg">歷史趨勢走勢</h2>
                            <p class="text-xs text-base-content/60">
                                {{ $store->name }} vs {{ $compareLabel }}（按{{ match ($trend['granularity'] ?? 'day') { 'month' => '每月', 'week' => '每週', default => '每日' } }}）
                            </p>
                        </div>

                        <div class="join">
                            <button
                                type="button"
                                wire:click="setTrendMetric('wait_group')"
                                class="btn join-item btn-xs {{ $trendMetric === 'wait_group' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                組數
                            </button>
                            <button
                                type="button"
                                wire:click="setTrendMetric('wait_time')"
                                class="btn join-item btn-xs {{ $trendMetric === 'wait_time' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                時間
                            </button>
                            <button
                                type="button"
                                wire:click="setTrendMetric('cutoff')"
                                class="btn join-item btn-xs {{ $trendMetric === 'cutoff' ? 'btn-primary' : 'btn-ghost border border-base-300' }}"
                            >
                                停飛
                            </button>
                        </div>
                    </div>

                    <div
                        x-data="branchTrendChart()"
                        wire:ignore
                        class="min-h-[290px] w-full"
                    >
                        <div x-ref="chart" class="w-full"></div>
                    </div>
                </div>
            </div>

            {{-- Hourly Profile Overlay (1 col on xl) --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div>
                        <h2 class="text-base font-bold sm:text-lg">全日分時走勢對比</h2>
                        <p class="text-xs text-base-content/60">
                            11:00–21:00 平均輪候組數 ({{ $compareLabel }})
                        </p>
                    </div>

                    <div
                        x-data="branchHourlyCurveChart()"
                        wire:ignore
                        class="min-h-[290px] w-full"
                    >
                        <div x-ref="chart" class="w-full"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Rank History + Cutoff Timeline Grid --}}
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            {{-- Monthly HK Rank History --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold sm:text-lg">全港人氣排名演變 (按月)</h2>
                            <p class="text-xs text-base-content/60">
                                愈高代表愈受歡迎（僅計滿 15 個營業日的月份）
                            </p>
                        </div>
                        @if($summary['best_monthly_rank'])
                            <span class="badge badge-primary badge-soft badge-sm tabular-nums">
                                最佳 #{{ $summary['best_monthly_rank'] }}
                            </span>
                        @endif
                    </div>

                    <div
                        x-data="branchRankHistoryChart()"
                        wire:ignore
                        class="min-h-[270px] w-full"
                    >
                        <div x-ref="chart" class="w-full"></div>
                    </div>
                </div>
            </div>

            {{-- Monthly Evening Cutoff History --}}
            <div class="card border border-base-300/70 bg-base-100 shadow-sm">
                <div class="card-body gap-3 p-4">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold sm:text-lg">晚市停飛時間走勢 (按月)</h2>
                            <p class="text-xs text-base-content/60">
                                追蹤分店截飛時間提早或推遲趨勢（17:00 後）
                            </p>
                        </div>
                        @if($cutoffHistory['earliest_ever'])
                            <span class="badge badge-warning badge-soft badge-sm tabular-nums">
                                最早 {{ $cutoffHistory['earliest_ever']['formatted'] }} ({{ $cutoffHistory['earliest_ever']['stat_date'] }})
                            </span>
                        @endif
                    </div>

                    <div
                        x-data="branchCutoffHistoryChart()"
                        wire:ignore
                        class="min-h-[270px] w-full"
                    >
                        <div x-ref="chart" class="w-full"></div>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>

<x-apexcharts-assets />

@script
<script>
    const isDarkTheme = () => document.documentElement.classList.contains('dark');
    const chartTextColor = () => isDarkTheme() ? '#a6adbb' : '#4b5563';
    const chartGridColor = () => isDarkTheme() ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.08)';
    const escapeHtml = (str) => String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    const sanitizeSeries = (series) => (series || []).map((s) => ({
        ...s,
        name: escapeHtml(s.name),
    }));
    const readBranchPayload = (key) => {
        const el = document.getElementById('branch-analytics-payload');
        if (!el) return {};
        try {
            const parsed = JSON.parse(el.textContent || '{}');
            return parsed[key] || {};
        } catch {
            return {};
        }
    };
    const formatClockMinutes = (val) => {
        if (val === null || val === undefined || Number.isNaN(Number(val))) {
            return '—';
        }
        const rounded = Math.round(Number(val));
        const h = String(Math.floor(rounded / 60)).padStart(2, '0');
        const m = String(rounded % 60).padStart(2, '0');
        return `${h}:${m}`;
    };

    Alpine.data('branchHeatmapChart', () => {
        let chart = null;

        const buildOptions = (data) => {
            const maxVal = Math.max(10, Number(data.max_value || 0));
            const q1 = Math.round(maxVal * 0.2);
            const q2 = Math.round(maxVal * 0.45);
            const q3 = Math.round(maxVal * 0.72);

            return {
                chart: {
                    type: 'heatmap',
                    height: 300,
                    toolbar: { show: false },
                    fontFamily: 'inherit',
                    background: 'transparent',
                },
                series: sanitizeSeries(data.series),
                plotOptions: {
                    heatmap: {
                        radius: 4,
                        enableShades: false,
                        colorScale: {
                            ranges: [
                                { from: 0, to: 0.4, name: '無人/極少', color: isDarkTheme() ? '#1f2937' : '#f1f5f9' },
                                { from: 0.41, to: Math.max(1, q1), name: '輕鬆', color: '#10b981' },
                                { from: Math.max(1.01, q1 + 0.01), to: Math.max(2, q2), name: '適中', color: '#f59e0b' },
                                { from: Math.max(2.01, q2 + 0.01), to: Math.max(3, q3), name: '繁忙', color: '#f97316' },
                                { from: Math.max(3.01, q3 + 0.01), to: Math.max(4, maxVal + 100), name: '極爆', color: '#ef4444' },
                            ],
                        },
                    },
                },
                dataLabels: {
                    enabled: true,
                    style: {
                        fontSize: '10px',
                        colors: ['#ffffff'],
                    },
                    formatter: (val) => (val !== null && val !== undefined && val > 0) ? Math.round(val) : '',
                },
                stroke: {
                    width: 2,
                    colors: [isDarkTheme() ? '#1d232a' : '#ffffff'],
                },
                xaxis: {
                    labels: { style: { colors: chartTextColor(), fontSize: '11px' } },
                    axisBorder: { show: false },
                    axisTicks: { show: false },
                },
                yaxis: {
                    labels: { style: { colors: chartTextColor(), fontSize: '11px' } },
                },
                legend: {
                    position: 'top',
                    horizontalAlign: 'right',
                    labels: { colors: chartTextColor() },
                },
                tooltip: {
                    theme: isDarkTheme() ? 'dark' : 'light',
                    custom: ({ seriesIndex, dataPointIndex, w }) => {
                        const point = w.config.series[seriesIndex]?.data?.[dataPointIndex];
                        const dayName = w.config.series[seriesIndex]?.name || '';
                        if (!point || point.y === null || point.y === undefined) {
                            return `<div class="p-2 text-xs"><b>${dayName} ${point?.x ?? ''}</b><br>無數據</div>`;
                        }
                        return `<div class="p-2 text-xs space-y-0.5">
                            <div class="font-bold">${dayName} ${point.x}</div>
                            <div>平均輪候：<b>${point.avg_wg}</b> 組</div>
                            <div>平均等候：<b>${point.avg_wt}</b> 分鐘</div>
                            <div>期內最高：<b>${point.peak_wg}</b> 組</div>
                        </div>`;
                    },
                },
            };
        };

        let latestData = {};

        return {
            init() {
                latestData = readBranchPayload('heatmap');
                this.renderChart(latestData);
                $wire.on('branch-analytics-updated', ({ payload }) => {
                    if (payload?.heatmap) {
                        latestData = payload.heatmap;
                        this.renderChart(latestData);
                    }
                });
                this._onThemeChanged = () => this.renderChart(latestData);
                window.addEventListener('theme-changed', this._onThemeChanged);
            },
            renderChart(data) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') return;
                if (chart) chart.destroy();
                chart = new ApexCharts(this.$refs.chart, buildOptions(data || {}));
                chart.render();
            },
            destroy() {
                if (this._onThemeChanged) window.removeEventListener('theme-changed', this._onThemeChanged);
                if (chart) { chart.destroy(); chart = null; }
            },
        };
    });

    Alpine.data('branchTrendChart', () => {
        let chart = null;

        const buildOptions = (data) => {
            const isCutoff = data.metric === 'cutoff';
            const isHeadToHead = data.compare_type === 'store';
            const unitSuffix = data.metric === 'wait_time' ? ' 分鐘' : ' 組';

            return {
                chart: {
                    type: 'area',
                    height: 290,
                    toolbar: { show: false },
                    zoom: { enabled: false },
                    fontFamily: 'inherit',
                    background: 'transparent',
                },
                series: sanitizeSeries(data.series),
                xaxis: {
                    categories: data.labels || [],
                    labels: {
                        style: { colors: chartTextColor(), fontSize: '11px' },
                        rotate: -30,
                        hideOverlappingLabels: true,
                    },
                    axisBorder: { show: false },
                    axisTicks: { show: false },
                },
                yaxis: {
                    labels: {
                        style: { colors: chartTextColor(), fontSize: '11px' },
                        formatter: (val) => isCutoff ? formatClockMinutes(val) : Math.round(val),
                    },
                },
                colors: isHeadToHead ? ['#0ea5e9', '#f97316'] : ['#0ea5e9', '#94a3b8'],
                stroke: {
                    curve: 'smooth',
                    width: [2.5, 2],
                    dashArray: isHeadToHead ? [0, 0] : [0, 5],
                },
                fill: {
                    type: 'gradient',
                    gradient: {
                        shadeIntensity: 1,
                        opacityFrom: 0.28,
                        opacityTo: 0.02,
                        stops: [0, 95, 100],
                    },
                },
                dataLabels: { enabled: false },
                grid: { borderColor: chartGridColor(), strokeDashArray: 3 },
                legend: {
                    position: 'top',
                    horizontalAlign: 'right',
                    labels: { colors: chartTextColor() },
                },
                tooltip: {
                    theme: isDarkTheme() ? 'dark' : 'light',
                    y: {
                        formatter: (val) => {
                            if (val === null || val === undefined) return '無數據';
                            return isCutoff ? formatClockMinutes(val) : `${Number(val).toFixed(1)}${unitSuffix}`;
                        },
                    },
                },
            };
        };

        let latestData = {};

        return {
            init() {
                latestData = readBranchPayload('trend');
                this.renderChart(latestData);
                $wire.on('branch-analytics-updated', ({ payload }) => {
                    if (payload?.trend) {
                        latestData = payload.trend;
                        this.renderChart(latestData);
                    }
                });
                this._onThemeChanged = () => this.renderChart(latestData);
                window.addEventListener('theme-changed', this._onThemeChanged);
            },
            renderChart(data) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') return;
                if (chart) chart.destroy();
                chart = new ApexCharts(this.$refs.chart, buildOptions(data || {}));
                chart.render();
            },
            destroy() {
                if (this._onThemeChanged) window.removeEventListener('theme-changed', this._onThemeChanged);
                if (chart) { chart.destroy(); chart = null; }
            },
        };
    });

    Alpine.data('branchHourlyCurveChart', () => {
        let chart = null;

        const buildOptions = (data) => ({
            chart: {
                type: 'line',
                height: 290,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'inherit',
                background: 'transparent',
            },
            series: sanitizeSeries(data.series),
            xaxis: {
                categories: data.labels || [],
                labels: { style: { colors: chartTextColor(), fontSize: '11px' } },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                labels: {
                    style: { colors: chartTextColor(), fontSize: '11px' },
                    formatter: (val) => Math.round(val),
                },
            },
            colors: ['#0ea5e9', '#f97316'],
            stroke: { curve: 'smooth', width: [3, 2], dashArray: [0, 4] },
            markers: { size: 3 },
            grid: { borderColor: chartGridColor(), strokeDashArray: 3 },
            legend: {
                position: 'top',
                horizontalAlign: 'right',
                labels: { colors: chartTextColor() },
            },
            tooltip: {
                theme: isDarkTheme() ? 'dark' : 'light',
                y: { formatter: (val) => (val !== null && val !== undefined) ? `${Number(val).toFixed(1)} 組` : '無數據' },
            },
        });

        let latestData = {};

        return {
            init() {
                latestData = readBranchPayload('hourly_curve');
                this.renderChart(latestData);
                $wire.on('branch-analytics-updated', ({ payload }) => {
                    if (payload?.hourly_curve) {
                        latestData = payload.hourly_curve;
                        this.renderChart(latestData);
                    }
                });
                this._onThemeChanged = () => this.renderChart(latestData);
                window.addEventListener('theme-changed', this._onThemeChanged);
            },
            renderChart(data) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') return;
                if (chart) chart.destroy();
                chart = new ApexCharts(this.$refs.chart, buildOptions(data || {}));
                chart.render();
            },
            destroy() {
                if (this._onThemeChanged) window.removeEventListener('theme-changed', this._onThemeChanged);
                if (chart) { chart.destroy(); chart = null; }
            },
        };
    });

    Alpine.data('branchRankHistoryChart', () => {
        let chart = null;

        const buildOptions = (data) => ({
            chart: {
                type: 'line',
                height: 270,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'inherit',
                background: 'transparent',
            },
            series: sanitizeSeries(data.series),
            xaxis: {
                categories: data.labels || [],
                labels: {
                    style: { colors: chartTextColor(), fontSize: '11px' },
                    rotate: -30,
                    hideOverlappingLabels: true,
                },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                reversed: true,
                min: 1,
                max: Number(data.max_rank || 46),
                labels: {
                    style: { colors: chartTextColor(), fontSize: '11px' },
                    formatter: (val) => `#${Math.round(val)}`,
                },
            },
            colors: ['#8b5cf6', '#f97316'],
            stroke: { curve: 'smooth', width: [2.5, 2] },
            markers: { size: 3 },
            grid: { borderColor: chartGridColor(), strokeDashArray: 3 },
            legend: {
                position: 'top',
                horizontalAlign: 'right',
                labels: { colors: chartTextColor() },
            },
            tooltip: {
                theme: isDarkTheme() ? 'dark' : 'light',
                y: { formatter: (val) => val ? `全港第 #${Math.round(val)} 名` : '無紀錄' },
            },
            noData: {
                text: '暫無符合滿 15 日的月度排名',
                style: { color: chartTextColor() },
            },
        });

        let latestData = {};

        return {
            init() {
                latestData = readBranchPayload('rank_history');
                this.renderChart(latestData);
                $wire.on('branch-analytics-updated', ({ payload }) => {
                    if (payload?.rank_history) {
                        latestData = payload.rank_history;
                        this.renderChart(latestData);
                    }
                });
                this._onThemeChanged = () => this.renderChart(latestData);
                window.addEventListener('theme-changed', this._onThemeChanged);
            },
            renderChart(data) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') return;
                if (chart) chart.destroy();
                chart = new ApexCharts(this.$refs.chart, buildOptions(data || {}));
                chart.render();
            },
            destroy() {
                if (this._onThemeChanged) window.removeEventListener('theme-changed', this._onThemeChanged);
                if (chart) { chart.destroy(); chart = null; }
            },
        };
    });

    Alpine.data('branchCutoffHistoryChart', () => {
        let chart = null;

        const buildOptions = (data) => ({
            chart: {
                type: 'line',
                height: 270,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'inherit',
                background: 'transparent',
            },
            series: sanitizeSeries(data.series),
            xaxis: {
                categories: data.labels || [],
                labels: {
                    style: { colors: chartTextColor(), fontSize: '11px' },
                    rotate: -30,
                    hideOverlappingLabels: true,
                },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                labels: {
                    style: { colors: chartTextColor(), fontSize: '11px' },
                    formatter: (val) => formatClockMinutes(val),
                },
            },
            colors: ['#f59e0b', '#94a3b8'],
            stroke: { curve: 'smooth', width: [2.5, 2], dashArray: [0, 5] },
            markers: { size: 3 },
            grid: { borderColor: chartGridColor(), strokeDashArray: 3 },
            legend: {
                position: 'top',
                horizontalAlign: 'right',
                labels: { colors: chartTextColor() },
            },
            tooltip: {
                theme: isDarkTheme() ? 'dark' : 'light',
                y: { formatter: (val) => val ? formatClockMinutes(val) : '無停飛紀錄' },
            },
            noData: {
                text: '此分店暫無晚市停飛紀錄',
                style: { color: chartTextColor() },
            },
        });

        let latestData = {};

        return {
            init() {
                latestData = readBranchPayload('cutoff_history');
                this.renderChart(latestData);
                $wire.on('branch-analytics-updated', ({ payload }) => {
                    if (payload?.cutoff_history) {
                        latestData = payload.cutoff_history;
                        this.renderChart(latestData);
                    }
                });
                this._onThemeChanged = () => this.renderChart(latestData);
                window.addEventListener('theme-changed', this._onThemeChanged);
            },
            renderChart(data) {
                if (!this.$refs.chart || typeof ApexCharts === 'undefined') return;
                if (chart) chart.destroy();
                chart = new ApexCharts(this.$refs.chart, buildOptions(data || {}));
                chart.render();
            },
            destroy() {
                if (this._onThemeChanged) window.removeEventListener('theme-changed', this._onThemeChanged);
                if (chart) { chart.destroy(); chart = null; }
            },
        };
    });
</script>
@endscript
