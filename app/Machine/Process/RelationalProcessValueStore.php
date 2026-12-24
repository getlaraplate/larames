<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine\Process;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Laraplate\MES\Enums\MESTables;
use Laraplate\MES\Enums\SampleQuality;
use Laraplate\MES\Machine\States\MachineTime;
use Laraplate\MES\Machine\Support\IdempotentWriter;
use Laraplate\MES\Models\ProcessAggregate;
use Laraplate\MES\Models\ProcessSample as ProcessSampleRow;
use Override;

/**
 * The default process value store: raw samples and aggregates in the application database.
 *
 * Writing a sample marks its minute dirty; {@see self::rollup()} rebuilds the minute from the raw samples and
 * the hour from the minute aggregates (raw samples are pruned long before hours stop being useful). Buckets
 * follow the application timezone.
 */
final class RelationalProcessValueStore implements ProcessValueStore
{
    private const int CHUNK = 500;

    private const int PRUNE_CHUNK = 2000;

    private const int CLAIM_BATCH = 50;

    public function __construct(
        private readonly IdempotentWriter $writer,
    ) {}

    #[Override]
    public function write(array $samples): int
    {
        if ($samples === []) {
            return 0;
        }

        $connection = (new ProcessSampleRow())->getConnection();
        $now = now()->format('Y-m-d H:i:s');
        $stored = 0;
        $marks = [];

        foreach (array_chunk($samples, self::CHUNK) as $chunk) {
            $rows = [];

            foreach ($chunk as $sample) {
                $rows[] = [
                    'company_id' => $sample->company_id,
                    'signal_id' => $sample->signal_id,
                    'device_id' => $sample->device_id,
                    'work_center_id' => $sample->work_center_id,
                    'production_order_operation_id' => $sample->production_order_operation_id,
                    'ts' => MachineTime::db($sample->ts),
                    'value' => $sample->value,
                    'quality' => $sample->quality->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $bucket = MachineTime::local($sample->ts)->startOfMinute()->format('Y-m-d H:i:s.v');
                $marks["{$sample->signal_id}|{$bucket}"] = ['company_id' => $sample->company_id, 'signal_id' => $sample->signal_id, 'bucket_start' => $bucket];
            }

            $stored += $this->writer->insertMany($connection, MESTables::ProcessSamples->value, $rows);
        }

        $this->mark(array_values($marks));

        return $stored;
    }

    #[Override]
    public function aggregates(int $signal_id, DateTimeInterface $from, DateTimeInterface $to, string $resolution): array
    {
        $rows = ProcessAggregate::query()
            ->withoutGlobalScopes()
            ->toBase()
            ->where('signal_id', $signal_id)
            ->where('resolution', $resolution)
            ->where('bucket_start', '>=', MachineTime::db(Carbon::parse($from)))
            ->where('bucket_start', '<', MachineTime::db(Carbon::parse($to)))
            ->orderBy('bucket_start')
            ->get();

        return array_values($rows->map(fn (object $row): ProcessAggregateRow => new ProcessAggregateRow(
            (int) $row->signal_id,
            (string) $row->resolution,
            $this->moment($row->bucket_start),
            $this->number($row->min),
            $this->number($row->max),
            $this->number($row->avg),
            $this->number($row->last),
            (int) $this->number($row->count),
        ))->all());
    }

    #[Override]
    public function rollup(int $limit = 500): int
    {
        // The minute still open is left alone (it keeps receiving samples and its mark stays for a later run). Marks
        // are claimed (read and deleted) a small batch at a time, each batch rebuilt and committed on its own: a sample
        // stored from now on marks its minute again and survives for the next run, one stored before is seen by the
        // rebuild, and a failure puts back only the batch in flight. No timestamp comparison tells a new mark apart.
        $cutoff = $this->openMinute();
        // Only the marks present now: one set while the run goes on waits for the next run, so a run always ends.
        $ceiling = $this->db()->table(MESTables::ProcessDirtyBuckets->value)->where('bucket_start', '<', $cutoff)->max('id');
        $rebuilt = 0;
        $remaining = $limit;

        while ($ceiling !== null && $remaining > 0) {
            [$claimed, $done] = $this->rollupBatch(min(self::CLAIM_BATCH, $remaining), $cutoff, (int) $ceiling);

            if ($claimed === 0) {
                break;
            }

            $rebuilt += $done;
            $remaining -= $claimed;
        }

        return $rebuilt;
    }

    #[Override]
    public function hasPendingRollup(): bool
    {
        return $this->db()->table(MESTables::ProcessDirtyBuckets->value)->where('bucket_start', '<', $this->openMinute())->exists();
    }

    #[Override]
    public function prune(DateTimeInterface $before): int
    {
        $limit = MachineTime::db(Carbon::parse($before));

        return $this->deleteInChunks(fn (): Builder => $this->samples()->where('ts', '<', $limit));
    }

    #[Override]
    public function pruneAggregates(DateTimeInterface $before): int
    {
        $limit = MachineTime::db(Carbon::parse($before));

        return $this->deleteInChunks(fn (): Builder => $this->aggregateRows()->where('resolution', '1m')->where('bucket_start', '<', $limit));
    }

    #[Override]
    public function operationStatistics(int $operation_id, array $ranges): array
    {
        $query = $this->samples();
        $rows = $query
            ->where('production_order_operation_id', $operation_id)
            ->where('quality', '!=', SampleQuality::Bad->value)
            ->groupBy('signal_id')
            ->select('signal_id')
            ->selectRaw(self::sampleStatistics($query) . ', MIN(ts) as first_ts, MAX(ts) as last_ts')
            ->orderBy('signal_id')
            ->get();

        $statistics = [];

        foreach ($rows as $row) {
            $range = $ranges[(int) $row->signal_id] ?? null;
            $statistics[] = new ProcessStatistics(
                (int) $row->signal_id,
                $this->number($row->min_value),
                $this->number($row->max_value),
                $this->number($row->avg_value),
                (int) $this->number($row->samples),
                $range === null ? 0 : $this->outOfRange($operation_id, (int) $row->signal_id, $range),
                $this->moment($row->first_ts),
                $this->moment($row->last_ts),
            );
        }

        return $statistics;
    }

    /**
     * The statistics of a set of raw samples. `value` is a reserved word on Db2, so it goes through the grammar, as
     * the aggregate columns `min`, `max`, `avg` and `count` do in {@see self::rebuildHour()}.
     */
    private static function sampleStatistics(Builder $query): string
    {
        return sprintf(
            'MIN(%1$s) as min_value, MAX(%1$s) as max_value, AVG(%1$s) as avg_value, COUNT(*) as samples',
            $query->getGrammar()->wrap('value'),
        );
    }

    /**
     * Deletes the rows a query matches a chunk at a time, so one statement never locks millions of rows (and stays
     * under the parameter limit of the strictest driver).
     *
     * @param  Closure(): Builder  $matching
     */
    private function deleteInChunks(Closure $matching): int
    {
        $deleted = 0;

        do {
            $ids = $matching()->orderBy('id')->limit(self::PRUNE_CHUNK)->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $deleted += $matching()->whereIn('id', $ids)->delete();
        } while (count($ids) === self::PRUNE_CHUNK);

        return $deleted;
    }

    private function db(): Connection
    {
        return (new ProcessSampleRow())->getConnection();
    }

    /**
     * @param  array{min: ?float, max: ?float}  $range
     */
    private function outOfRange(int $operation_id, int $signal_id, array $range): int
    {
        if ($range['min'] === null && $range['max'] === null) {
            return 0;
        }

        return $this->samples()
            ->where('production_order_operation_id', $operation_id)
            ->where('signal_id', $signal_id)
            ->where('quality', '!=', SampleQuality::Bad->value)
            ->where(static function (Builder $query) use ($range): void {
                if ($range['min'] !== null) {
                    $query->where('value', '<', $range['min']);
                }

                if ($range['max'] !== null) {
                    $query->orWhere('value', '>', $range['max']);
                }
            })
            ->count();
    }

    /**
     * The start of the minute in progress: a mark at or after it is not rolled up yet.
     */
    private function openMinute(): string
    {
        return MachineTime::db(CarbonImmutable::now()->startOfMinute());
    }

    /**
     * Claims, deletes and rebuilds one batch of marks in its own transaction.
     *
     * @return array{int, int} marks claimed, minute buckets rebuilt
     */
    private function rollupBatch(int $size, string $cutoff, int $ceiling): array
    {
        return $this->db()->transaction(function () use ($size, $cutoff, $ceiling): array {
            $table = MESTables::ProcessDirtyBuckets->value;
            $marks = $this->db()->table($table)->where('bucket_start', '<', $cutoff)->where('id', '<=', $ceiling)->orderBy('id')->limit($size)->lockForUpdate()->get();

            if ($marks->isEmpty()) {
                return [0, 0];
            }

            $this->db()->table($table)->whereIn('id', $marks->pluck('id')->all())->delete();

            $raw_cutoff = MachineTime::db(CarbonImmutable::now()->subDays(config()->integer('mes.machine.raw_retention_days'))->startOfMinute());
            $minutes = [];
            $hours = [];

            foreach ($marks as $mark) {
                $bucket = $this->moment($mark->bucket_start)->format('Y-m-d H:i:s.v');

                if ($bucket >= $raw_cutoff) {
                    $minutes["{$mark->signal_id}|{$bucket}"] = [(int) $mark->company_id, (int) $mark->signal_id, $bucket];
                }

                $hour = $this->moment($bucket)->startOfHour()->format('Y-m-d H:i:s.v');
                $hours["{$mark->signal_id}|{$hour}"] = [(int) $mark->company_id, (int) $mark->signal_id, $hour];
            }

            $rebuilt = $this->rebuildMinutes(array_values($minutes));

            foreach ($hours as [$company_id, $signal_id, $hour]) {
                $this->rebuildHour($company_id, $signal_id, $hour);
            }

            return [$marks->count(), $rebuilt];
        });
    }

    /**
     * Rebuilds a set of minutes from their raw samples. The database aggregates them: one statement (a UNION ALL, one
     * grouped branch per minute, so no vendor date function is needed) returns the statistics of the good samples,
     * and one bounded lookup returns the last value of each minute. Nothing but one row per minute reaches PHP.
     *
     * @param  list<array{int, int, string}>  $minutes  company, signal and bucket start of each minute
     * @return int how many minutes were rebuilt (the ones whose raw samples are gone keep their aggregate)
     */
    private function rebuildMinutes(array $minutes): int
    {
        if ($minutes === []) {
            return 0;
        }

        $stats = [];

        foreach ($this->minuteStatistics($minutes) as $row) {
            $stats[$row->signal_id . '|' . $this->bucketOf($row->first_ts)] = $row;
        }

        $lasts = $this->lastValues($stats);
        $rebuilt = 0;
        $aggregates = [];

        foreach ($minutes as [$company_id, $signal_id, $bucket]) {
            $row = $stats["{$signal_id}|{$bucket}"] ?? null;

            if ($row === null) {
                continue;
            }

            $rebuilt++;
            $good = (int) $this->number($row->good);

            if ($good === 0) {
                $this->aggregateRows()->where('signal_id', $signal_id)->where('resolution', '1m')->where('bucket_start', $bucket)->delete();

                continue;
            }

            if (! isset($lasts["{$signal_id}|{$bucket}"])) {
                // Never write an invented last value: the minute is skipped and its existing aggregate stays as it is.
                Log::warning('Process rollup: the last good sample of a minute could not be read, the minute was not rebuilt.', ['signal_id' => $signal_id, 'bucket_start' => $bucket]);
                $rebuilt--;

                continue;
            }

            $aggregates[] = $this->aggregateRow($company_id, $signal_id, '1m', $bucket, $this->number($row->min_value), $this->number($row->max_value), $this->number($row->sum_value) / $good, $lasts["{$signal_id}|{$bucket}"], $good);
        }

        $this->upsertAggregates($aggregates);

        return $rebuilt;
    }

    /**
     * One row per minute that still has raw samples: all samples seen, the good ones counted, their min, max and sum,
     * and the instant of the last good one (unique per signal, so it names that sample).
     *
     * @param  list<array{int, int, string}>  $minutes
     * @return Collection<int, object>
     */
    private function minuteStatistics(array $minutes): Collection
    {
        $query = null;

        foreach ($minutes as [, $signal_id, $bucket]) {
            $end = $this->moment($bucket)->addMinute()->format('Y-m-d H:i:s.v');
            $samples = $this->samples();
            $grammar = $samples->getGrammar();
            [$value, $quality, $ts] = [$grammar->wrap('value'), $grammar->wrap('quality'), $grammar->wrap('ts')];
            $good = "CASE WHEN {$quality} <> ? THEN 1 ELSE 0 END";
            $branch = $samples
                ->where('signal_id', $signal_id)->where('ts', '>=', $bucket)->where('ts', '<', $end)
                ->groupBy('signal_id')
                ->select('signal_id')
                ->selectRaw(sprintf(
                    'MIN(%1$s) as first_ts, MAX(CASE WHEN %2$s <> ? THEN %1$s END) as last_ts, SUM(%3$s) as good, MIN(CASE WHEN %2$s <> ? THEN %4$s END) as min_value, MAX(CASE WHEN %2$s <> ? THEN %4$s END) as max_value, SUM(CASE WHEN %2$s <> ? THEN %4$s ELSE 0 END) as sum_value',
                    $ts,
                    $quality,
                    $good,
                    $value,
                ), array_fill(0, 5, SampleQuality::Bad->value));

            $query = $query === null ? $branch : $query->unionAll($branch);
        }

        return $query?->get() ?? new Collection();
    }

    /**
     * The value of the last good sample of each minute, one bounded lookup.
     *
     * @param  array<string, object>  $stats
     * @return array<string, float> by signal and minute
     */
    private function lastValues(array $stats): array
    {
        $wanted = array_filter($stats, static fn (object $row): bool => $row->last_ts !== null);

        if ($wanted === []) {
            return [];
        }

        $rows = $this->samples()
            ->select(['signal_id', 'ts', 'value'])
            ->where(static function (Builder $query) use ($wanted): void {
                foreach ($wanted as $row) {
                    $query->orWhere(static fn (Builder $sample): Builder => $sample->where('signal_id', $row->signal_id)->where('ts', $row->last_ts));
                }
            })
            ->get();

        $lasts = [];

        foreach ($rows as $row) {
            $lasts[$row->signal_id . '|' . $this->bucketOf($row->ts)] = $this->number($row->value);
        }

        return $lasts;
    }

    /**
     * The minute a timestamp read back from the driver falls in, in the store's own format.
     */
    private function bucketOf(mixed $timestamp): string
    {
        return $this->moment($timestamp)->startOfMinute()->format('Y-m-d H:i:s.v');
    }

    /**
     * Rebuilds one hour from the one-minute aggregates inside it.
     */
    private function rebuildHour(int $company_id, int $signal_id, string $hour): void
    {
        $end = $this->moment($hour)->addHour()->format('Y-m-d H:i:s.v');
        $minutes = fn (): Builder => $this->aggregateRows()->where('signal_id', $signal_id)->where('resolution', '1m')->where('bucket_start', '>=', $hour)->where('bucket_start', '<', $end);

        $hour_minutes = $minutes();
        $grammar = $hour_minutes->getGrammar();
        $stats = $hour_minutes->selectRaw(sprintf(
            'MIN(%1$s) as min_value, MAX(%2$s) as max_value, SUM(%3$s) as samples, SUM(%4$s * %3$s) as weighted',
            $grammar->wrap('min'),
            $grammar->wrap('max'),
            $grammar->wrap('count'),
            $grammar->wrap('avg'),
        ))->first();
        $samples = $stats === null ? 0 : (int) $this->number($stats->samples);

        if ($stats === null || $samples === 0) {
            $this->aggregateRows()->where('signal_id', $signal_id)->where('resolution', '1h')->where('bucket_start', $hour)->delete();

            return;
        }

        $last = $minutes()->orderByDesc('bucket_start')->value('last');

        $this->upsertAggregate($company_id, $signal_id, '1h', $hour, $this->number($stats->min_value), $this->number($stats->max_value), $this->number($stats->weighted) / $samples, $this->number($last), $samples);
    }

    private function upsertAggregate(int $company_id, int $signal_id, string $resolution, string $bucket, float $min, float $max, float $avg, float $last, int $count): void
    {
        $this->upsertAggregates([$this->aggregateRow($company_id, $signal_id, $resolution, $bucket, $min, $max, $avg, $last, $count)]);
    }

    /**
     * @return array<string, int|float|string>
     */
    private function aggregateRow(int $company_id, int $signal_id, string $resolution, string $bucket, float $min, float $max, float $avg, float $last, int $count): array
    {
        $now = now()->format('Y-m-d H:i:s');

        return ['company_id' => $company_id, 'signal_id' => $signal_id, 'resolution' => $resolution, 'bucket_start' => $bucket, 'min' => $min, 'max' => $max, 'avg' => $avg, 'last' => $last, 'count' => $count, 'created_at' => $now, 'updated_at' => $now];
    }

    /**
     * @param  list<array<string, int|float|string>>  $rows
     */
    private function upsertAggregates(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->db()->table(MESTables::ProcessAggregates->value)->upsert($rows, ['signal_id', 'resolution', 'bucket_start'], ['min', 'max', 'avg', 'last', 'count', 'updated_at']);
    }

    /**
     * @param  list<array{company_id: int, signal_id: int, bucket_start: string}>  $marks
     */
    private function mark(array $marks): void
    {
        $at = now()->format('Y-m-d H:i:s.v');

        foreach (array_chunk($marks, self::CHUNK) as $chunk) {
            $this->db()->table(MESTables::ProcessDirtyBuckets->value)->upsert(
                array_map(static fn (array $mark): array => $mark + ['marked_at' => $at], $chunk),
                ['signal_id', 'bucket_start'],
                ['marked_at'],
            );
        }
    }

    private function samples(): Builder
    {
        return ProcessSampleRow::query()->withoutGlobalScopes()->toBase();
    }

    private function aggregateRows(): Builder
    {
        return ProcessAggregate::query()->withoutGlobalScopes()->toBase();
    }

    private function moment(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse(is_string($value) ? $value : '1970-01-01 00:00:00', config()->string('app.timezone'));
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
