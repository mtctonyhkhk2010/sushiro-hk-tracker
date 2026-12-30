<?php

namespace App\Console\Commands;

use App\Services\StoreStatsAggregator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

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
        $dbTimezoneOption = $this->option('db-timezone');
        $configuredTimezone = config('services.sushiro.stats_db_timezone');
        $dbTimezone = is_string($dbTimezoneOption) && $dbTimezoneOption !== ''
            ? $dbTimezoneOption
            : (is_string($configuredTimezone) && $configuredTimezone !== '' ? $configuredTimezone : null);

        $fromOption = $this->option('from');
        $toOption = $this->option('to');
        $hasFrom = is_string($fromOption) && $fromOption !== '';
        $hasTo = is_string($toOption) && $toOption !== '';

        if ($this->option('all') && ($hasFrom || $hasTo)) {
            $this->error('Cannot combine --all with --from or --to.');

            return self::FAILURE;
        }

        try {
            if ($this->option('all')) {
                $bounds = $aggregator->resolveHistoricalBounds($dbTimezone);

                if ($bounds === null) {
                    $this->warn('No historical records or statistics found to aggregate.');

                    return self::SUCCESS;
                }

                $from = $bounds['from'];
                $to = $bounds['to'];
            } else {
                $days = max(1, (int) $this->option('days'));
                $to = $hasTo ? $this->parseDateOption($toOption, '--to') : now()->toImmutable()->startOfDay();
                $from = $hasFrom ? $this->parseDateOption($fromOption, '--from') : $to->subDays($days - 1);
            }

            if ($from->greaterThan($to)) {
                $this->error('The --from date must be on or before the --to date.');

                return self::FAILURE;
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
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Done! Aggregated {$result['hourly_rows']} hourly rows and {$result['daily_rows']} daily rows across {$result['chunks']} chunk(s).");

        return self::SUCCESS;
    }

    protected function parseDateOption(string $value, string $optionName): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new InvalidArgumentException("Invalid {$optionName} date format (expected YYYY-MM-DD): {$value}");
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value)->startOfDay();
        } catch (Throwable) {
            throw new InvalidArgumentException("Invalid {$optionName} calendar date: {$value}");
        }
    }
}
