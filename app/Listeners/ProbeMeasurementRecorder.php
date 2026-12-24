<?php

declare(strict_types=1);

namespace Laraplate\MES\Listeners;

use DomainException;
use Laraplate\Core\Cache\Labels\CacheLabel;
use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\MES\Events\OutOfToleranceMeasured;
use Laraplate\MES\Events\ProbeMeasured;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Machine\States\MachineTime;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\QualityCheckMeasurement;
use Laraplate\MES\Models\QualityPlanCharacteristic;
use Laraplate\MES\Models\UnattributedMeasurement;
use Laraplate\MES\Services\QualityCheckService;
use Laraplate\MES\Services\UnattributedMeasurementAssigner;

/**
 * Puts each probe measurement on the quality check of its operation: the check whose plan holds the
 * characteristic of the signal. The limits come from that characteristic. The check resolves when every
 * characteristic has its required samples. A measurement that no check can take waits in the unattributed
 * table. A value outside the limits is announced the first time it is stored, whatever happens to the check.
 * A sample is stored once, so processing a message again changes nothing.
 *
 * The samples of one event are recorded in one transaction: the signals are locked, what is already stored, the
 * characteristics and the checks read once, and the waiting measurements inserted in one statement. A measurement a
 * check takes is recorded and the check resolved sample by sample, as the check's status decides what the next one does.
 */
final class ProbeMeasurementRecorder
{
    /**
     * Rows per insert statement: under the 2100 parameters of SQL Server with rows of eleven columns.
     */
    private const int SQLSRV_CHUNK = 150;

    private const int CHUNK = 500;

    /**
     * The checks looked up by operation and plan in the batch, the missing ones included.
     *
     * @var array<string, ?QualityCheck>
     */
    private array $checks_by_key = [];

    public function __construct(
        private readonly QualityCheckService $checks,
        private readonly UnattributedMeasurementAssigner $assigner,
        private readonly CacheLabelInvalidator $invalidator,
    ) {}

    public function handle(ProbeMeasured $event): void
    {
        $samples = array_values(array_filter($event->samples, static fn (ResolvedSample $sample): bool => is_numeric($sample->sample->value)));

        if ($samples === []) {
            return;
        }

        $this->checks_by_key = [];
        $announcements = $samples[0]->device->getConnection()->transaction(fn (): array => $this->record($event, $samples));

        foreach ($announcements as $announcement) {
            OutOfToleranceMeasured::dispatch(...[
                'company_id' => $announcement->company_id,
                'quality_check_id' => $announcement->quality_check_id,
                'signal_id' => $announcement->signal_id,
                'characteristic' => $announcement->characteristic,
                'value' => $announcement->value,
                'lower' => $announcement->lower,
                'upper' => $announcement->upper,
            ]);
        }
    }

    /**
     * @param  non-empty-list<ResolvedSample>  $samples
     * @return list<OutOfToleranceMeasured> what to announce, in sample order: the samples stored now that are out of limits
     */
    private function record(ProbeMeasured $event, array $samples): array
    {
        $signal_ids = array_values(array_unique(array_map(static fn (ResolvedSample $sample): int => $sample->signal->id, $samples)));
        sort($signal_ids);

        // One writer per signal at a time: the existence checks below are not backed by a unique index.
        MachineSignal::query()->withoutGlobalScopes()->whereKey($signal_ids)->orderBy('id')->lockForUpdate()->get();

        $stored = $this->storedMoments($signal_ids, $samples);
        $characteristic_ids = array_values(array_unique(array_filter(array_map(static fn (ResolvedSample $sample): ?int => $sample->signal->quality_plan_characteristic_id, $samples), static fn (?int $id): bool => $id !== null)));
        $characteristics = $characteristic_ids === [] ? [] : QualityPlanCharacteristic::query()->findMany($characteristic_ids)->keyBy('id')->all();
        $announcements = [];
        $waiting = [];

        foreach ($samples as $position => $sample) {
            $moment = MachineTime::db($sample->sample->ts);

            if (isset($stored[$sample->signal->id][$moment])) {
                continue;
            }

            $stored[$sample->signal->id][$moment] = true;
            $characteristic = $sample->signal->quality_plan_characteristic_id === null ? null : ($characteristics[$sample->signal->quality_plan_characteristic_id] ?? null);
            $value = (float) $sample->sample->value;
            $serial = isset($sample->sample->context['serial']) ? (string) $sample->sample->context['serial'] : null;
            $check = $characteristic instanceof QualityPlanCharacteristic ? $this->checkFor($sample->production_order_operation_id, $characteristic) : null;

            if (! $check instanceof QualityCheck) {
                $waiting[$position] = ['sample' => $sample, 'moment' => $moment, 'characteristic' => $characteristic, 'value' => $value, 'serial' => $serial];

                continue;
            }

            $this->checks->record($check, [[
                'characteristic' => $characteristic->characteristic,
                'nominal' => $characteristic->nominal,
                'lower_limit' => $characteristic->lower_limit,
                'upper_limit' => $characteristic->upper_limit,
                'measured_value' => $value,
                'quality_plan_characteristic_id' => $characteristic->id,
                'serial' => $serial,
                'measured_at' => MachineTime::local($sample->sample->ts),
                'source' => 'machine',
                'machine_signal_id' => $sample->signal->id,
            ]]);

            $this->checks->resolveWhenComplete($check);
            $announcements[$position] = $this->announcement($event, $sample, $characteristic, $value, $check);
        }

        foreach ($this->wait($event, $waiting) as $position => $check) {
            $item = $waiting[$position];
            $announcements[$position] = $this->announcement($event, $item['sample'], $item['characteristic'], $item['value'], $check);
        }

        ksort($announcements);

        return array_values(array_filter($announcements));
    }

    /**
     * Stores the measurements no check took, in one statement per chunk. The check of an operation may have been created
     * while they were being stored: it would not look for measurements that were not there yet, so their check is
     * looked for once more, and the measurements it takes are put on it.
     *
     * @param  array<int, array{sample: ResolvedSample, moment: string, characteristic: ?QualityPlanCharacteristic, value: float, serial: ?string}>  $waiting  by sample position
     * @return array<int, ?QualityCheck> by sample position, the check that took the measurement meanwhile
     */
    private function wait(ProbeMeasured $event, array $waiting): array
    {
        if ($waiting === []) {
            return [];
        }

        $rows = [];

        foreach ($waiting as $item) {
            $row = new UnattributedMeasurement()->forceFill([
                'company_id' => $event->company_id,
                'signal_id' => $item['sample']->signal->id,
                'device_id' => $event->device_id,
                'work_center_id' => $event->work_center_id,
                'production_order_operation_id' => $item['sample']->production_order_operation_id,
                'ts' => MachineTime::local($item['sample']->sample->ts),
                'value' => $item['value'],
                'serial' => $item['serial'],
                'context' => $item['sample']->sample->context === [] ? null : $item['sample']->sample->context,
            ]);
            $row->updateTimestamps();
            $rows[] = $row->getAttributes();
        }

        $model = new UnattributedMeasurement();
        $chunk = $model->getConnection()->getDriverName() === 'sqlsrv' ? self::SQLSRV_CHUNK : self::CHUNK;

        foreach (array_chunk($rows, $chunk) as $statement) {
            UnattributedMeasurement::query()->insert($statement);
        }

        // The insert fires no model event: the cached reads of the table go as a create would make them go.
        $this->invalidator->flushLabels($model, CacheLabel::table($model->getTable()));

        $found = [];
        $checks = [];

        foreach ($waiting as $position => $item) {
            $characteristic = $item['characteristic'];
            $operation_id = $item['sample']->production_order_operation_id;

            if (! $characteristic instanceof QualityPlanCharacteristic || $operation_id === null) {
                $checks[$position] = null;

                continue;
            }

            $key = $operation_id . '|' . $characteristic->quality_plan_id;

            if (! array_key_exists($key, $found)) {
                unset($this->checks_by_key[$key]);
                $found[$key] = $this->checkFor($operation_id, $characteristic);
            }

            $checks[$position] = $found[$key];

            if ($found[$key] instanceof QualityCheck) {
                $this->assignWaiting($item['sample']->signal->id, $item['moment'], $found[$key]);
            }
        }

        return $checks;
    }

    private function assignWaiting(int $signal_id, string $moment, QualityCheck $check): void
    {
        $row = UnattributedMeasurement::query()->withoutGlobalScopes()->where('signal_id', $signal_id)->where('ts', $moment)->first();

        if (! $row instanceof UnattributedMeasurement) {
            return;
        }

        try {
            $this->assigner->assign($row, $check);
        } catch (DomainException) {
            // Taken by the attaching of the check meanwhile.
        }
    }

    private function announcement(ProbeMeasured $event, ResolvedSample $sample, ?QualityPlanCharacteristic $characteristic, float $value, ?QualityCheck $check): ?OutOfToleranceMeasured
    {
        if (! $characteristic instanceof QualityPlanCharacteristic || ! $this->isOutOfLimits($characteristic, $value)) {
            return null;
        }

        return new OutOfToleranceMeasured(
            $event->company_id,
            $check?->id,
            $sample->signal->id,
            $characteristic->characteristic,
            $value,
            $characteristic->lower_limit === null ? null : (float) $characteristic->lower_limit,
            $characteristic->upper_limit === null ? null : (float) $characteristic->upper_limit,
        );
    }

    /**
     * The moments already stored for the signals of the batch, in its time span, waiting or on a check.
     *
     * @param  list<int>  $signal_ids
     * @param  non-empty-list<ResolvedSample>  $samples
     * @return array<int, array<string, true>> by signal and moment
     */
    private function storedMoments(array $signal_ids, array $samples): array
    {
        $moments = array_map(static fn (ResolvedSample $sample): string => MachineTime::db($sample->sample->ts), $samples);
        $span = [min($moments), max($moments)];
        $stored = [];

        foreach (UnattributedMeasurement::query()->withoutGlobalScopes()->whereIn('signal_id', $signal_ids)->whereBetween('ts', $span)->get(['signal_id', 'ts']) as $row) {
            $stored[$row->signal_id][MachineTime::db($row->ts)] = true;
        }

        foreach (QualityCheckMeasurement::query()->whereIn('machine_signal_id', $signal_ids)->whereBetween('measured_at', $span)->get(['machine_signal_id', 'measured_at']) as $row) {
            if ($row->machine_signal_id !== null && $row->measured_at !== null) {
                $stored[$row->machine_signal_id][MachineTime::db($row->measured_at)] = true;
            }
        }

        return $stored;
    }

    /**
     * The check of the operation whose plan holds the characteristic, whatever its status; asked once per batch.
     */
    private function checkFor(?int $operation_id, QualityPlanCharacteristic $characteristic): ?QualityCheck
    {
        if ($operation_id === null) {
            return null;
        }

        $key = $operation_id . '|' . $characteristic->quality_plan_id;

        if (! array_key_exists($key, $this->checks_by_key)) {
            $this->checks_by_key[$key] = QualityCheck::query()
                ->where('production_order_operation_id', $operation_id)
                ->where('quality_plan_id', $characteristic->quality_plan_id)
                ->orderByDesc('id')
                ->first();
        }

        return $this->checks_by_key[$key];
    }

    private function isOutOfLimits(QualityPlanCharacteristic $characteristic, float $value): bool
    {
        return ($characteristic->lower_limit !== null && $value < (float) $characteristic->lower_limit)
            || ($characteristic->upper_limit !== null && $value > (float) $characteristic->upper_limit);
    }
}
