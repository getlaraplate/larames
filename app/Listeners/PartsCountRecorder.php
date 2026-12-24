<?php

declare(strict_types=1);

namespace Laraplate\MES\Listeners;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Events\PartsCounted;
use Laraplate\MES\Machine\Counts\CounterDelta;
use Laraplate\MES\Machine\Counts\CountPoint;
use Laraplate\MES\Machine\Counts\CountTimeline;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Machine\States\MachineTime;
use Laraplate\MES\Machine\Support\IdempotentWriter;
use Laraplate\MES\Models\MachineCount;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Services\OperationCountTally;
use RuntimeException;

/**
 * Stores the pieces counted: one row per count sample with its delta (see {@see CounterDelta}). A sample is
 * written once (unique per signal and moment); a late sample is inserted by its time and the row after it
 * is recomputed against it, so processing a message again, or in another order, leaves the same rows.
 *
 * The samples of one event (one message of one device) are written together, in one transaction: the rows around
 * them are read once, the deltas worked out in memory, the new rows inserted in one statement and the machine
 * quantities of their operations added to ({@see OperationCountTally::add()}). The transaction first locks the
 * batch's signal rows, so two batches of one signal (an overlapping job once its overlap lock expired, a
 * reprocessing) run one after the other and each reads what the other committed. Only this recorder takes that lock:
 * {@see \Laraplate\MES\Services\MachineCountAssigner::assign()} changes the operation of stored rows without it, which
 * touches neither deltas nor raw values. The insert count is checked as a last guard: fewer rows stored than planned
 * fails the batch, and the retry reads them.
 *
 * The window read binds the batch's signal ids once in an `IN` list and has two `limit 1` arms per signal, so its
 * size grows with the distinct count signals of one device's message (a handful in practice: good, scrap, total).
 * Oracle caps an `IN` list at 1000 items, far above that.
 *
 * Sample values and quantities are rounded to the four decimals of the count columns before they are compared,
 * stored or added up, so every database holds, and every recount sums, what PostgreSQL and MySQL would store, and the
 * order the samples arrive in does not change the rows.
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
        $signal_ids = array_values(array_unique(array_map(static fn (ResolvedSample $sample): int => $sample->signal->id, $samples)));
        sort($signal_ids);

        // One writer per signal at a time, locked in id order: the rows read below stay current until the commit.
        MachineSignal::query()->withoutGlobalScopes()->whereKey($signal_ids)->orderBy('id')->lockForUpdate()->get();

        $timelines = $this->window($signal_ids, $samples);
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
            $value = $this->quantity((float) $sample->sample->value);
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
            $delta = $this->quantity(CounterDelta::between($previous?->raw_value, $value, $mode, $rollover));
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

            $recomputed = $this->quantity(CounterDelta::between($value, $next->raw_value, $mode, $rollover));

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
                if ($recomputed !== $this->quantity($old)) {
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
     * one before it and the first one after it. One statement whose parts each seek the `(signal_id, ts)` index: the
     * span, then one `limit 1` per signal and side, each wrapped as a derived table so every grammar accepts it.
     *
     * @param  non-empty-list<int>  $signal_ids
     * @param  non-empty-list<ResolvedSample>  $samples
     * @return array<int, CountTimeline> by signal
     */
    private function window(array $signal_ids, array $samples): array
    {
        $moments = array_map(static fn (ResolvedSample $sample): string => MachineTime::db($sample->sample->ts), $samples);
        $from = min($moments);
        $to = max($moments);
        $query = MachineCount::query()->whereIn('signal_id', $signal_ids)->whereBetween('ts', [$from, $to]);

        foreach ($signal_ids as $index => $signal_id) {
            $query->unionAll($this->nearest($signal_id, '<', $from, "previous_{$index}"))
                ->unionAll($this->nearest($signal_id, '>', $to, "following_{$index}"));
        }

        $timelines = [];

        foreach ($query->get() as $row) {
            $timelines[$row->signal_id] ??= new CountTimeline();
            $timelines[$row->signal_id]->put(MachineTime::db($row->ts), new CountPoint((float) $row->raw_value, model: $row));
        }

        return $timelines;
    }

    /**
     * The row of the signal nearest to the moment on one side of it.
     *
     * @param  '<'|'>'  $side
     */
    private function nearest(int $signal_id, string $side, string $moment, string $alias): QueryBuilder
    {
        $nearest = MachineCount::query()
            ->where('signal_id', $signal_id)
            ->where('ts', $side, $moment)
            ->orderBy('ts', $side === '<' ? 'desc' : 'asc')
            ->limit(1)
            ->toBase();

        return $nearest->newQuery()->fromSub($nearest, $alias);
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
        $deltas[$operation_id][$column] = $this->quantity($deltas[$operation_id][$column] + $delta);
    }

    /**
     * A quantity as the count columns hold it: four decimals, half away from zero, as PostgreSQL and MySQL round.
     */
    private function quantity(float $value): float
    {
        return round($value, 4);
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
