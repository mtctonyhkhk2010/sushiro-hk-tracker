<?php

namespace App\Console\Commands;

use App\Services\StoreStatsAggregator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class AggregateStoreStats extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:aggregate-store-stats
        {--from= : Inclusive start date (YYYY-MM-DD)}
        {--to= : Inclusive end date (YYYY-MM-DD)}
        {--days=2 : Number of recent days to aggregate when --from/--all are omitted}
        {--all : Backfill all historical records and cutoffs}
        {--db-timezone= : Optional MySQL session timezone offset (e.g. +00:00)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Aggregate historical store queue records and cutoffs into hourly and daily rollup tables';

    /**
     * Execute the console command.
     */
    public function handle(StoreStatsAggregator $aggregator): int
    {
        $dbTimezone = $this->option('db-timezone');
        $dbTimezone = is_string($dbTimezone) && $dbTimezone !== '' ? $dbTimezone : null;

        if ($this->option('all')) {
            $bounds = $aggregator->resolveHistoricalBounds($dbTimezone);

            if ($bounds === null) {
                $this->warn('No historical records or statistics found to aggregate.');

                return self::SUCCESS;
            }

            $from = $bounds['from'];
            $to = $bounds['to'];
        } else {
            $toOption = $this->option('to');
            $fromOption = $this->option('from');
            $days = max(1, (int) $this->option('days'));

            $to = is_string($toOption) && $toOption !== ''
                ? CarbonImmutable::parse($toOption)->startOfDay()
                : now()->toImmutable()->startOfDay();

            $from = is_string($fromOption) && $fromOption !== ''
                ? CarbonImmutable::parse($fromOption)->startOfDay()
                : $to->subDays($days - 1);
        }

        $this->info("Aggregating store stats from {$from->toDateString()} to {$to->toDateString()}...");

        $result = $aggregator->aggregateRange(
            $from,
            $to,
            $dbTimezone,
            function (string $chunkFrom, string $chunkTo, int $hourly, int $daily): void {
                $this->line("  [{$chunkFrom} .. {$chunkTo}] hourly: {$hourly}, daily: {$daily}");
            },
        );

        $this->info("Done! Upserted {$result['hourly_rows']} hourly rows and {$result['daily_rows']} daily rows across {$result['chunks']} chunk(s).");

        return self::SUCCESS;
    }
}
