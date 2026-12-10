<?php

declare(strict_types=1);

namespace Modules\MES\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\MES\Enums\SignalRole;
use Modules\MES\Events\PartsCounted;
use Modules\MES\Machine\Counts\CounterDelta;
use Modules\MES\Machine\Counts\CountPoint;
use Modules\MES\Machine\Counts\CountTimeline;
use Modules\MES\Machine\Data\ResolvedSample;
use Modules\MES\Machine\States\MachineTime;
use Modules\MES\Machine\Support\IdempotentWriter;
use Modules\MES\Models\MachineCount;
use Modules\MES\Services\OperationCountTally;
use RuntimeException;

/**
 * Stores the pieces counted: one row per count sample with its delta (see {@see CounterDelta}). A sample is
 * written once (unique per signal and moment); a late sample is inserted by its time and the row after it
 * is recomputed against it, so processing a message again, or in another order, leaves the same rows.
 *
 * The samples of one event (one message of one device) are written together, in one transaction: the rows around
 * them are read once, the deltas worked out in memory, the new rows inserted in one statement and the machine
 * quantities of their operations added to ({@see OperationCountTally::add()}). The device's messages are processed
 * one at a time ({@see \Modules\MES\Jobs\ProcessMachineMessageJob} does not overlap per source), so the rows read
 * stay current until the commit; a row that shows up meanwhile fails the batch, and the retry reads it.
 */
final class PartsCountRecorder
{
    public function __construct(
        private readonly IdempotentWriter $writer,
        private readonly OperationCountTally $tally,
    ) {}

    public function handle(PartsCounted $event): void
    {
        $samples = array_values(array_filter(
            $event->samples,
            fn (ResolvedSample $sample): bool => is_numeric($sample->sample->value) && $this->columnOf($sample->signal->role) !== null,
        ));

        if ($samples === []) {
            return;
        }

        $tally = $samples[0]->device->getConnection()->transaction(fn (): array => $this->record($event, $samples));

        // Already stored rows and what an addition cannot express are recounted, so a retry repairs a tally that failed.
        foreach ($tally['recount'] as $operation_id) {
            $this->tally->refresh($operation_id);
        }

        $this->tally->announce($tally['added']);
    }

    /**
     * @param  non-empty-list<ResolvedSample>  $samples
     * @return array{added: list<int>, recount: list<int>}
     */
    private function record(PartsCounted $event, array $samples): array
    {
        $timelines = $this->window($samples);
        $rows = [];
        $changed = [];
        $deltas = [];
        $stored = [];
        $now = now()->format('Y-m-d H:i:s');

        foreach ($samples as $sample) {
            $signal = $sample->signal;
            $column = $this->columnOf($signal->role) ?? 'total';
            $config = is_array($signal->config) ? $signal->config : [];
            $mode = ($config['mode'] ?? 'cumulative') === 'delta' ? 'delta' : 'cumulative';
            $rollover = isset($config['rollover_max']) && is_numeric($config['rollover_max']) ? (float) $config['rollover_max'] : null;
            $value = (float) $sample->sample->value;
            $moment = MachineTime::db($sample->sample->ts);
            $timeline = $timelines[$signal->id] ?? new CountTimeline();
            $timelines[$signal->id] = $timeline;

            if ($timeline->has($moment)) {
                if ($sample->production_order_operation_id !== null) {
                    $stored[$sample->production_order_operation_id] = true;
                }

                continue;
            }

            $previous = $timeline->before($moment);
            $delta = CounterDelta::between($previous?->raw_value, $value, $mode, $rollover);
            $rows[] = [
                'company_id' => $event->company_id,
                'signal_id' => $signal->id,
                'device_id' => $event->device_id,
                'work_center_id' => $event->work_center_id,
                'production_order_operation_id' => $sample->production_order_operation_id,
                'ts' => $moment,
                'good' => $column === 'good' ? $delta : 0.0,
                'scrap' => $column === 'scrap' ? $delta : 0.0,
                'total' => $column === 'total' ? $delta : 0.0,
                'raw_value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->addDelta($deltas, $sample->production_order_operation_id, $column, $delta);
            $timeline->put($moment, new CountPoint($value, row: array_key_last($rows)));
            $next = $timeline->after($moment);

            if (! $next instanceof CountPoint || $mode !== 'cumulative') {
                continue;
            }

            $recomputed = CounterDelta::between($value, $next->raw_value, $mode, $rollover);

            if ($next->row !== null && isset($rows[$next->row])) {
                $pending = $rows[$next->row];
                $old = $pending[$column];
                $pending[$column] = $recomputed;
                $rows[$next->row] = $pending;
                $this->addDelta($deltas, $pending['production_order_operation_id'], $column, $recomputed - $old);
            } elseif ($next->model instanceof MachineCount) {
                $old = (float) match ($column) {
                    'good' => $next->model->good,
                    'scrap' => $next->model->scrap,
                    'total' => $next->model->total,
                };
                $next->model->forceFill([$column => $recomputed]);
                $this->addDelta($deltas, $next->model->production_order_operation_id, $column, $recomputed - $old);

                // Saved once at the end; touched when any of the saves per sample would have written it.
                if ($this->decimal($recomputed) !== $this->decimal($old)) {
                    $changed[spl_object_id($next->model)] = $next->model;
                }
            }
        }

        $tally = $this->tally->add($event->device_id, array_diff_key($deltas, $stored));
        $table = new MachineCount()->getTable();

        if ($rows !== [] && $this->writer->insertMany($samples[0]->device->getConnection(), $table, $rows) !== count($rows)) {
            throw new RuntimeException("Count rows of device {$event->device_id} were written by another process meanwhile; processing the message again reads them.");
        }

        foreach ($changed as $model) {
            $model->isDirty() ? $model->save() : $model->touch();
        }

        return ['added' => $tally['added'], 'recount' => array_values(array_unique([...$tally['recount'], ...array_keys($stored)]))];
    }

    /**
     * The stored rows of the signals of the batch it needs: the ones inside its time span and, per signal, the last
     * one before it and the first one after it. One query.
     *
     * @param  non-empty-list<ResolvedSample>  $samples
     * @return array<int, CountTimeline> by signal
     */
    private function window(array $samples): array
    {
        $moments = array_map(static fn (ResolvedSample $sample): string => MachineTime::db($sample->sample->ts), $samples);
        $from = min($moments);
        $to = max($moments);
        $signal_ids = array_values(array_unique(array_map(static fn (ResolvedSample $sample): int => $sample->signal->id, $samples)));
        $table = new MachineCount()->getTable();

        $rows = MachineCount::query()
            ->whereIn('signal_id', $signal_ids)
            ->where(static fn (Builder $query): Builder => $query
                ->whereBetween('ts', [$from, $to])
                ->orWhere('ts', static fn (QueryBuilder $previous): QueryBuilder => $previous->from($table, 'previous')->selectRaw('MAX(ts)')->whereColumn('previous.signal_id', "{$table}.signal_id")->where('previous.ts', '<', $from))
                ->orWhere('ts', static fn (QueryBuilder $next): QueryBuilder => $next->from($table, 'following')->selectRaw('MIN(ts)')->whereColumn('following.signal_id', "{$table}.signal_id")->where('following.ts', '>', $to)))
            ->get();
        $timelines = [];

        foreach ($rows as $row) {
            $timelines[$row->signal_id] ??= new CountTimeline();
            $timelines[$row->signal_id]->put(MachineTime::db($row->ts), new CountPoint((float) $row->raw_value, model: $row));
        }

        return $timelines;
    }

    /**
     * @param  array<int, array{good: float, scrap: float, total: float}>  $deltas
     * @param  'good'|'scrap'|'total'  $column
     */
    private function addDelta(array &$deltas, ?int $operation_id, string $column, float $delta): void
    {
        if ($operation_id === null) {
            return;
        }

        $deltas[$operation_id] ??= ['good' => 0.0, 'scrap' => 0.0, 'total' => 0.0];
        $deltas[$operation_id][$column] += $delta;
    }

    /**
     * A quantity as the count columns hold it, four decimals.
     */
    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }

    /**
     * The machine count column a counter signal feeds, null for a signal that counts nothing.
     *
     * @return 'good'|'scrap'|'total'|null
     */
    private function columnOf(SignalRole $role): ?string
    {
        return match ($role) {
            SignalRole::GoodCount => 'good',
            SignalRole::ScrapCount => 'scrap',
            SignalRole::TotalCount => 'total',
            default => null,
        };
    }
}
