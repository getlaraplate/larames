<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laraplate\MES\Enums\MachineState;
use Laraplate\MES\Enums\ProductionOrderOperationStatus;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Events\MachineStateObserved;
use Laraplate\MES\Events\OperationTargetReached;
use Laraplate\MES\Events\OutOfToleranceMeasured;
use Laraplate\MES\Events\PartsCounted;
use Laraplate\MES\Events\ProbeMeasured;
use Laraplate\MES\Listeners\MachineStateRecorder;
use Laraplate\MES\Listeners\PartsCountRecorder;
use Laraplate\MES\Listeners\ProbeMeasurementRecorder;
use Laraplate\MES\Machine\Data\NormalizedSample;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Machine\Data\ResolvedSignal;
use Laraplate\MES\Machine\OperationAttributor;
use Laraplate\MES\Models\MachineCount;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\MachineStateInterval;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\QualityCheckMeasurement;
use Laraplate\MES\Models\QualityPlan;
use Laraplate\MES\Models\QualityPlanCharacteristic;
use Laraplate\MES\Models\UnattributedMeasurement;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
    $this->travelTo(CarbonImmutable::parse('2026-10-06 12:00:00', config()->string('app.timezone')));
});

/**
 * The output the recorders wrote before they worked per batch, captured once from the per-sample implementation.
 *
 * @return array<string, mixed>
 */
function batchGolden(string $name): array
{
    $golden = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/machine-batches/golden.json'), true, flags: JSON_THROW_ON_ERROR);

    return $golden[$name];
}

/**
 * A counting device on a work center with two operations in progress: `a` reaches its planned 300 pieces.
 *
 * @return array{device: MachineDevice, signals: array<string, MachineSignal>, operations: array<string, ProductionOrderOperation>}
 */
function batchCountRig(): array
{
    $work_center = WorkCenter::factory()->create();
    $device = MachineDevice::factory()->create(['work_center_id' => $work_center->id]);
    $operations = [];

    foreach (['a' => 300, 'b' => 100000] as $label => $planned) {
        $order = ProductionOrder::factory()->create(['quantity_planned' => $planned]);
        $operations[$label] = ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'work_center_id' => $work_center->id, 'status' => ProductionOrderOperationStatus::InProgress->value]);
    }

    $signals = [
        'good' => MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'good', 'role' => SignalRole::GoodCount->value, 'config' => ['mode' => 'cumulative', 'rollover_max' => 1000]]),
        'scrap' => MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'scrap', 'role' => SignalRole::ScrapCount->value, 'config' => ['mode' => 'delta']]),
        'total' => MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'total', 'role' => SignalRole::TotalCount->value, 'config' => ['mode' => 'cumulative']]),
    ];

    return ['device' => $device, 'signals' => $signals, 'operations' => $operations];
}

/**
 * The samples of step `$k`: a cumulative good counter that rolls over at 1000 and is reset once, a scrap delta on
 * even steps, a cumulative total reset once; steps are 7.125 s apart, attributed to `a`, then none, then `b`, then `a`.
 *
 * @param  array<string, mixed>  $rig
 * @return list<ResolvedSample>
 */
function batchCountStep(array $rig, int $k): array
{
    $ts = CarbonImmutable::parse('2026-10-05 08:00:00', config()->string('app.timezone'))->addMilliseconds($k * 7125);
    $label = match (true) {
        $k < 90 => 'a',
        $k < 100 => null,
        $k < 180 => 'b',
        default => 'a',
    };
    $operation_id = $label === null ? null : $rig['operations'][$label]->id;
    $values = [
        'good' => $k === 60 ? 5 : (900 + 7 * $k) % 1001,
        'scrap' => $k % 2 === 0 ? ($k % 4 === 0 ? 1 : 0) : null,
        'total' => $k === 120 ? 2 : 500 + 9 * $k,
    ];
    $samples = [];

    foreach ($values as $key => $value) {
        if ($value !== null) {
            $samples[] = new ResolvedSample($rig['device'], $rig['signals'][$key], new NormalizedSample('d', $key, $ts, (float) $value), $operation_id);
        }
    }

    return $samples;
}

/**
 * @param  array<string, mixed>  $rig
 * @param  iterable<int>  $steps
 */
function batchCounts(array $rig, iterable $steps): PartsCounted
{
    $samples = [];

    foreach ($steps as $k) {
        array_push($samples, ...batchCountStep($rig, $k));
    }

    $device = $rig['device'];

    return new PartsCounted((int) $device->company_id, $device->id, (int) $device->work_center_id, $samples);
}

/**
 * @param  array<string, mixed>  $rig
 * @return array{rows: list<list<mixed>>, tally: array<string, list<mixed>>}
 */
function batchCountOutput(array $rig): array
{
    $keys = array_flip(array_map(static fn (MachineSignal $signal): int => $signal->id, $rig['signals']));
    $labels = array_flip(array_map(static fn (ProductionOrderOperation $operation): int => $operation->id, $rig['operations']));
    $rows = MachineCount::query()->toBase()->orderBy('ts')->orderBy('signal_id')->get()->map(static fn (object $row): array => [
        $keys[$row->signal_id],
        $row->ts,
        (float) $row->good,
        (float) $row->scrap,
        (float) $row->total,
        (float) $row->raw_value,
        $row->production_order_operation_id === null ? null : $labels[$row->production_order_operation_id],
        $row->created_at,
        $row->updated_at,
    ])->all();
    $tally = [];

    foreach ($rig['operations'] as $label => $operation) {
        $fresh = $operation->fresh();
        $tally[$label] = [(float) $fresh->machine_good_quantity, (float) $fresh->machine_scrap_quantity, $fresh->target_reached_at?->format('Y-m-d H:i:s')];
    }

    return ['rows' => $rows, 'tally' => $tally];
}

/**
 * @return list<string> the SQL of what ran
 */
function batchQueries(callable $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $queries;
}

it('writes a count history with late, duplicate, earliest, rolled-over and reset samples like the per-sample recorder did', function (): void {
    Event::fake([OperationTargetReached::class]);
    $rig = batchCountRig();
    $recorder = resolve(PartsCountRecorder::class);

    $recorder->handle(batchCounts($rig, range(0, 190, 10)));
    $late = batchCounts($rig, [...array_values(array_filter(range(1, 199), static fn (int $k): bool => $k % 10 !== 0)), 50, 100]);
    $samples = [];

    // The same good sample twice in one message, the second with another value: the first one stays.
    foreach ($late->samples as $sample) {
        $samples[] = $sample;

        if ($sample->signal->key === 'good' && $sample->sample->ts->equalTo(batchCountStep($rig, 55)[0]->sample->ts)) {
            $samples[] = new ResolvedSample($sample->device, $sample->signal, new NormalizedSample('d', 'good', $sample->sample->ts, 1.0), $sample->production_order_operation_id);
        }
    }

    $recorder->handle(new PartsCounted($late->company_id, $late->device_id, $late->work_center_id, $samples));
    // Step -3 is earlier than every stored row: it becomes the first row and the row of step 0 is recomputed against it.
    $recorder->handle(batchCounts($rig, [-3, ...range(200, 259)]));

    $announced = [];
    Event::assertDispatched(OperationTargetReached::class, static function (OperationTargetReached $event) use ($rig, &$announced): bool {
        $announced[] = [array_search($event->production_order_operation_id, array_map(static fn (ProductionOrderOperation $operation): int => $operation->id, $rig['operations']), true), $event->good, $event->planned];

        return true;
    });

    expect(batchCountOutput($rig) + ['announced' => $announced])->toBe(batchGolden('counts_history'));
});

it('writes a 500-sample count batch of one device in at most 8 queries, with the rows of the per-sample recorder', function (): void {
    Event::fake([OperationTargetReached::class]);
    $rig = batchCountRig();
    $recorder = resolve(PartsCountRecorder::class);
    $recorder->handle(batchCounts($rig, range(180, 189)));

    $queries = batchQueries(static fn () => $recorder->handle(batchCounts($rig, range(190, 389))));

    expect(batchCountOutput($rig))->toBe(batchGolden('counts_in_order'))
        ->and(count(batchCounts($rig, range(190, 389))->samples))->toBe(500)
        ->and(count($queries))->toBeLessThanOrEqual(8);
});

/**
 * The SQL without identifier quotes, whatever the driver quotes them with.
 */
function batchUnquoted(string $sql): string
{
    return mb_strtolower(str_replace(['"', '`', '[', ']'], '', $sql));
}

it('locks the count signals of the batch first, in id order', function (): void {
    $rig = batchCountRig();

    $queries = array_map(batchUnquoted(...), batchQueries(static fn () => resolve(PartsCountRecorder::class)->handle(batchCounts($rig, range(0, 3)))));
    $ids = array_map(static fn (MachineSignal $signal): int => $signal->id, $rig['signals']);
    sort($ids);

    expect($queries[0])->toStartWith('select * from mes_machine_signals where mes_machine_signals.id in (' . implode(', ', $ids) . ')')
        ->and($queries[0])->toContain('order by id asc')
        ->and(DB::getDriverName() === 'sqlite' || str_contains($queries[0], 'for update'))->toBeTrue();
});

it('reads the rows around a count batch with index seeks only, in as many statements whatever the history', function (): void {
    Event::fake([OperationTargetReached::class]);
    $statements = [];
    $windows = [];

    foreach ([0, 3000] as $history) {
        $rig = batchCountRig();
        $rows = [];

        for ($k = 1; $k <= $history; $k++) {
            foreach (['good', 'total'] as $key) {
                $rows[] = ['company_id' => $rig['device']->company_id, 'signal_id' => $rig['signals'][$key]->id, 'device_id' => $rig['device']->id, 'work_center_id' => $rig['device']->work_center_id, 'production_order_operation_id' => null, 'ts' => CarbonImmutable::parse('2026-10-05 08:00:00', config()->string('app.timezone'))->subSeconds($k)->format('Y-m-d H:i:s.v'), 'good' => 0, 'scrap' => 0, 'total' => 0, 'raw_value' => $key === 'good' ? 900 : 500, 'created_at' => now(), 'updated_at' => now()];
            }
        }

        foreach (array_chunk($rows, 400) as $chunk) {
            MachineCount::query()->insert($chunk);
        }

        $queries = array_map(batchUnquoted(...), batchQueries(static fn () => resolve(PartsCountRecorder::class)->handle(batchCounts($rig, range(0, 9)))));
        $statements[] = count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, ' mes_')));
        $windows[] = array_values(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from mes_machine_counts')))[0];
    }

    expect($statements[0])->toBe($statements[1])
        ->and($windows[1])->not->toContain('max(')
        ->and($windows[1])->not->toContain('min(')
        ->and(mb_substr_count($windows[1], 'union all'))->toBe(6)
        ->and(mb_substr_count($windows[1], 'limit 1'))->toBe(6);
});

/**
 * Makes the statement that writes `$table` with the binding `$value` fail, as a lost connection would.
 */
function batchFailWriting(string $table, string $value): void
{
    DB::listen(static function (Illuminate\Database\Events\QueryExecuted $query) use ($table, $value): void {
        if (str_starts_with(mb_strtolower($query->sql), 'insert') && str_contains($query->sql, $table) && in_array($value, $query->bindings, true)) {
            throw new RuntimeException('connection lost');
        }
    });
}

it('writes a count batch all or nothing', function (): void {
    $rig = batchCountRig();
    batchFailWriting('mes_machine_counts', '2026-10-05 08:00:07.125');

    expect(fn () => resolve(PartsCountRecorder::class)->handle(batchCounts($rig, range(0, 3))))->toThrow(RuntimeException::class)
        ->and(MachineCount::query()->count())->toBe(0);
});

it('looks an explicit operation reference up once per message, a reference that resolves to nothing included', function (): void {
    $signal = MachineSignal::factory()->create();
    $device = $signal->device;
    $target = new ResolvedSignal($device, $signal, (int) $device->work_center_id, (int) $device->company_id);
    $order = ProductionOrder::factory()->create(['company_id' => $device->company_id, 'number' => 'PO-1']);
    $operation = ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'work_center_id' => $device->work_center_id]);
    $attributor = resolve(OperationAttributor::class);
    $answers = [];

    $queries = batchQueries(static function () use ($attributor, $target, $operation, &$answers): void {
        for ($k = 0; $k < 50; $k++) {
            $ts = CarbonImmutable::parse('2026-10-05 08:00:00', config()->string('app.timezone'))->addSeconds($k);
            $answers[] = $attributor->attribute($target, new NormalizedSample('d', 's', $ts, 1, context: ['order_ref' => 'PO-1', 'operation_ref' => (string) $operation->id]))->production_order_operation_id;
            $answers[] = $attributor->attribute($target, new NormalizedSample('d', 's', $ts, 1, context: ['order_ref' => 'PO-404', 'operation_ref' => (string) $operation->id]))->production_order_operation_id;
            $answers[] = $attributor->attribute($target, new NormalizedSample('d', 's', $ts, 1, context: ['operation_ref' => '999999']))->production_order_operation_id;
        }
    });

    expect(array_count_values(array_map(static fn (?int $id): string => (string) $id, $answers)))->toBe([(string) $operation->id => 50, '' => 100])
        ->and(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'mes_production')))->toHaveCount(4);
});

it('records the states of a batch all or nothing', function (): void {
    $device = MachineDevice::factory()->create(['work_center_id' => WorkCenter::factory()->create()->id]);
    $signal = MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'state', 'role' => SignalRole::State->value, 'config' => ['map' => ['RUN' => 'running', 'STOP' => 'stopped']]]);
    $samples = [];

    foreach ([['08:00:00', MachineState::Running], ['08:05:00', MachineState::Stopped], ['08:09:00', MachineState::Running]] as [$time, $state]) {
        $ts = CarbonImmutable::parse("2026-10-05 {$time}", config()->string('app.timezone'));
        $samples[] = new ResolvedSample($device, $signal, new NormalizedSample('d', 'state', $ts, $state->value), null, $state);
    }

    batchFailWriting('mes_machine_state_intervals', '2026-10-05 08:09:00.000');

    expect(fn () => resolve(MachineStateRecorder::class)->handle(new MachineStateObserved((int) $device->company_id, $device->id, (int) $device->work_center_id, $samples)))->toThrow(RuntimeException::class)
        ->and(MachineStateInterval::query()->count())->toBe(0);
});

it('records a probe batch all or nothing', function (): void {
    $rig = batchProbeRig();
    batchFailWriting('mes_machine_unattributed_measurements', '2026-10-05 08:00:01.000');

    expect(fn () => resolve(ProbeMeasurementRecorder::class)->handle(batchProbes($rig, [['free', 1.0, '08:00:00', null], ['free', 2.0, '08:00:01', null]])))->toThrow(RuntimeException::class)
        ->and(UnattributedMeasurement::query()->count())->toBe(0);
});

/**
 * A probe on a work center, an operation with a pending check (`checked`), one without (`unchecked`), and a plan of
 * two characteristics: `dim_a` needs 3 samples, `dim_b` 2; `free` is a signal without characteristic.
 *
 * @return array{device: MachineDevice, signals: array<string, MachineSignal>, operations: array<string, ProductionOrderOperation>, check: QualityCheck}
 */
function batchProbeRig(): array
{
    $work_center = WorkCenter::factory()->create();
    $device = MachineDevice::factory()->create(['work_center_id' => $work_center->id]);
    $order = ProductionOrder::factory()->create();
    $operations = [
        'checked' => ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'work_center_id' => $work_center->id]),
        'unchecked' => ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'work_center_id' => $work_center->id]),
    ];
    $plan = QualityPlan::factory()->create();
    $signals = [];

    foreach (['dim_a' => 3, 'dim_b' => 2] as $name => $required) {
        $characteristic = QualityPlanCharacteristic::factory()->create(['quality_plan_id' => $plan->id, 'characteristic' => $name, 'nominal' => 10, 'lower_limit' => 9, 'upper_limit' => 11, 'required_samples' => $required]);
        $signals[$name] = MachineSignal::factory()->create(['device_id' => $device->id, 'key' => $name, 'role' => SignalRole::Measurement->value, 'config' => [], 'quality_plan_characteristic_id' => $characteristic->id]);
    }

    // The signal rules require a characteristic for this role; one left without it (the characteristic deleted) must not break the pipeline.
    $signals['free'] = MachineSignal::withoutEvents(static fn (): MachineSignal => MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'free', 'role' => SignalRole::Measurement->value, 'config' => [], 'quality_plan_characteristic_id' => null]));
    $check = QualityCheck::factory()->create(['name' => 'Probe check', 'production_order_id' => $order->id, 'production_order_operation_id' => $operations['checked']->id, 'quality_plan_id' => $plan->id]);

    return ['device' => $device, 'signals' => $signals, 'operations' => $operations, 'check' => $check];
}

/**
 * @param  array<string, mixed>  $rig
 * @param  list<array{string, float, string, ?string, 3?: array<string, string>}>  $samples  signal, value, time of 2026-10-05, operation label, context
 */
function batchProbes(array $rig, array $samples): ProbeMeasured
{
    $resolved = [];

    foreach ($samples as $sample) {
        [$key, $value, $time, $label] = $sample;
        $ts = CarbonImmutable::parse("2026-10-05 {$time}", config()->string('app.timezone'));
        $resolved[] = new ResolvedSample($rig['device'], $rig['signals'][$key], new NormalizedSample('d', $key, $ts, $value, context: $sample[4] ?? []), $label === null ? null : $rig['operations'][$label]->id);
    }

    $device = $rig['device'];

    return new ProbeMeasured((int) $device->company_id, $device->id, (int) $device->work_center_id, $resolved);
}

/**
 * @param  array<string, mixed>  $rig
 * @return array<string, mixed>
 */
function batchProbeOutput(array $rig): array
{
    $keys = array_flip(array_map(static fn (MachineSignal $signal): int => $signal->id, $rig['signals']));
    $labels = array_flip(array_map(static fn (ProductionOrderOperation $operation): int => $operation->id, $rig['operations']));
    $check = $rig['check']->fresh();

    return [
        'measurements' => QualityCheckMeasurement::query()->toBase()->orderBy('id')->get()->map(static fn (object $row): array => [
            $keys[$row->machine_signal_id], $row->characteristic, (float) $row->measured_value, (bool) $row->is_within_limits, $row->serial, $row->measured_at, $row->source, $row->quality_check_id === $check->id,
        ])->all(),
        'waiting' => UnattributedMeasurement::query()->toBase()->orderBy('id')->get()->map(static fn (object $row): array => [
            $keys[$row->signal_id], $row->ts, (float) $row->value, $row->serial, $row->context, $row->production_order_operation_id === null ? null : $labels[$row->production_order_operation_id], $row->assigned_at, $row->created_at, $row->updated_at,
        ])->all(),
        'check' => [$check->status->value, $check->checked_at?->format('Y-m-d H:i:s')],
        'non_conformances' => NonConformance::query()->orderBy('id')->pluck('description')->all(),
    ];
}

/**
 * @param  array<string, mixed>  $rig
 * @return list<list<mixed>>
 */
function batchAnnounced(array $rig): array
{
    $keys = array_flip(array_map(static fn (MachineSignal $signal): int => $signal->id, $rig['signals']));
    $announced = [];

    Event::assertDispatched(OutOfToleranceMeasured::class, static function (OutOfToleranceMeasured $event) use ($rig, $keys, &$announced): bool {
        $announced[] = [$keys[$event->signal_id], $event->quality_check_id === null ? null : $event->quality_check_id === $rig['check']->id, $event->characteristic, $event->value, $event->lower, $event->upper];

        return true;
    });

    return $announced;
}

it('records a probe batch on the check, in the waiting table and as announcements like the per-sample recorder did', function (): void {
    Event::fake([OutOfToleranceMeasured::class]);
    $rig = batchProbeRig();
    $recorder = resolve(ProbeMeasurementRecorder::class);

    $recorder->handle(batchProbes($rig, [['dim_a', 10.0, '08:00:00', 'checked', ['serial' => 'SN-1']], ['dim_b', 10.5, '08:00:01', 'checked']]));
    $recorder->handle(batchProbes($rig, [
        ['dim_a', 10.0, '08:00:00', 'checked', ['serial' => 'SN-1']],
        ['dim_a', 12.0, '08:01:00.250', 'checked', ['serial' => 'SN-2']],
        ['free', 3.5, '08:01:00.250', 'checked'],
        ['dim_a', 9.5, '08:02:00', 'unchecked', ['serial' => 'SN-3', 'lot' => 'L1']],
        ['dim_b', 8.0, '08:02:30', 'unchecked'],
        ['dim_a', 10.1, '08:03:00', 'checked'],
        ['dim_a', 10.1, '08:03:00', 'checked'],
        ['dim_b', 10.0, '08:03:30', 'checked'],
        ['dim_a', 13.0, '08:04:00', 'checked'],
        ['free', 4.5, '08:04:00', null],
        ['dim_a', 7.0, '08:05:00', null],
        ['dim_b', 10.2, '08:05:30', 'checked'],
    ]));
    $recorder->handle(batchProbes($rig, [['dim_a', 12.5, '08:06:00', 'checked'], ['dim_b', 10.0, '08:06:30', 'unchecked']]));

    expect(batchProbeOutput($rig) + ['announced' => batchAnnounced($rig)])->toBe(batchGolden('probes_history'));
});

it('writes a 500-sample probe batch no check takes in at most 8 queries, with the rows of the per-sample recorder', function (): void {
    Event::fake([OutOfToleranceMeasured::class]);
    $rig = batchProbeRig();
    $samples = [];

    for ($k = 0; $k < 500; $k++) {
        $samples[] = [['dim_a', 'dim_b', 'free'][$k % 3], 8.5 + ($k % 7) * 0.5, CarbonImmutable::parse('2026-10-05 08:00:00')->addMilliseconds($k * 1250)->format('H:i:s.v'), $k % 5 === 0 ? null : 'unchecked', $k % 4 === 0 ? ['serial' => "SN-{$k}"] : []];
    }

    $queries = batchQueries(static fn () => resolve(ProbeMeasurementRecorder::class)->handle(batchProbes($rig, $samples)));

    expect(batchProbeOutput($rig) + ['announced' => batchAnnounced($rig)])->toBe(batchGolden('probes_unattributed'))
        ->and(count($queries))->toBeLessThanOrEqual(8);
});
