<div x-data="store_wait_group">
    <div class="flex justify-between">
        @if($store->status === \App\Enums\StoreStatus::Open)
            <div class="font-bold @if($this->popularity == '比平時少人') text-emerald-300 @endif
            @if($this->popularity == '同平時差唔多人') text-sky-300 @endif
            @if($this->popularity == '比平時多人') text-red-300 @endif">{{ $this->popularity }}</div>
        @else
            <div></div>
        @endif
        <x-dropdown label="{{ $this->get_day_of_week_name($day_of_week) }}" class="btn-warning btn-sm" right>
            @for($i = 0; $i < 7; $i++)
                <x-menu-item :title="$this->get_day_of_week_name($i)" wire:click="update_day_of_week({{ $i }})" />
            @endfor
        </x-dropdown>
    </div>

    <div id="chart" class="min-h-[350px]" wire:ignore x-ref="chart"></div>
</div>

@assets
<script src="https://cdn.jsdelivr.net/npm/apexcharts@8.10.1"></script>
@endassets

@script
<script>
    Alpine.data('store_wait_group', () => {
        let chart = null;

        return {
            options: {
                series: [
                    {
                        name: '輪候人數',
                        data: @js($this->wait_groups_by_hour)
                    }
                ],
                xaxis: {
                    title: {
                        text: '時間',
                        style: {
                            color: '#a6adbb',
                        }
                    },
                    labels: {
                        style: {
                            colors: '#a6adbb',
                        },
                    }
                },
                yaxis: {
                    title: {
                        text: '人數',
                        style: {
                            color: '#a6adbb',
                        }
                    },
                    labels: {
                        style: {
                            colors: '#a6adbb',
                        },
                    }
                },
                chart: {
                    height: 350,
                    type: 'bar',
                    toolbar: {
                        show: false
                    },
                },
                plotOptions: {
                    bar: {
                        columnWidth: '98%'
                    }
                },
                colors: ['#00aee3'],
                dataLabels: {
                    enabled: false
                },
                legend: {
                    show: true,
                    markers: {
                        fillColors: ['#00aee3', '#d05da2']
                    }
                },
                fill: {
                    opacity: 1
                }
            },

            init()
            {
                this.show_chart();

                $wire.on('update_chart', (wait_groups_by_hour) => {
                    if (chart) {
                        chart.updateSeries([{
                            name: '輪候人數',
                            data: wait_groups_by_hour.value
                        }]);
                    } else {
                        this.options.series[0].data = wait_groups_by_hour.value;
                        this.show_chart();
                    }
                });
            },

            destroy()
            {
                if (chart) {
                    chart.destroy();
                    chart = null;
                }
            },

            show_chart()
            {
                if (chart) {
                    chart.destroy();
                }

                chart = new ApexCharts(this.$refs.chart, this.options);
                chart.render();
            },
        }
    });
</script>
@endscript
