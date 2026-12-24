<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laraplate\MES\Enums\ProductionOrderOperationStatus;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Events\OperationTargetReached;
use Laraplate\MES\Events\PartsCounted;
use Laraplate\MES\Listeners\PartsCountRecorder;
use Laraplate\MES\Machine\Data\NormalizedSample;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Services\OperationCountTally;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
});

function incrementalOperation(float $planned = 100000): ProductionOrderOperation
{
    $order = ProductionOrder::factory()->create(['quantity_planned' => $planned]);

    return ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'status' => ProductionOrderOperationStatus::InProgress->value]);
}

/**
 * A device on the work center of the operation with one counter per role given.
 *
 * @param  array<string, array<string, mixed>>  $counters  role => signal config
 * @return array{device: MachineDevice, signals: array<string, MachineSignal>}
 */
function incrementalDevice(ProductionOrderOperation $operation, array $counters): array
{
    $device = MachineDevice::factory()->create(['work_center_id' => $operation->work_center_id]);
    $signals = [];

    foreach ($counters as $role => $config) {
        $signals[$role] = MachineSignal::factory()->create(['device_id' => $device->id, 'key' => $role, 'role' => $role, 'config' => $config]);
    }

    return ['device' => $device, 'signals' => $signals];
}

/**
 * Feeds count samples ("role=value@HH:MM:SS") of 2026-10-05, attributed to the operation.
 *
 * @param  array<string, mixed>  $rig
 * @param  list<string>  $samples
 */
function incrementalFeed(array $rig, ProductionOrderOperation $operation, array $samples): void
{
    $resolved = [];

    foreach ($samples as $sample) {
        [$role, $rest] = explode('=', $sample);
        [$value, $time] = explode('@', $rest);
        $ts = CarbonImmutable::parse("2026-10-05 {$time}", config()->string('app.timezone'));
        $resolved[] = new ResolvedSample($rig['device'], $rig['signals'][$role], new NormalizedSample('d', $role, $ts, (float) $value), $operation->id);
    }

    usort($resolved, static fn (ResolvedSample $a, ResolvedSample $b): int => $a->sample->ts <=> $b->sample->ts);
    $device = $rig['device'];
    resolve(PartsCountRecorder::class)->handle(new PartsCounted((int) $device->company_id, $device->id, (int) $device->work_center_id, $resolved));
}

/**
 * @return array{float, float}
 */
function incrementalQuantities(ProductionOrderOperation $operation): array
{
    $fresh = $operation->fresh();

    return [(float) $fresh->machine_good_quantity, (float) $fresh->machine_scrap_quantity];
}

/**
 * The quantities a fresh recount gives, leaving the operation as it was.
 *
 * @return array{float, float}
 */
function incrementalRecounted(ProductionOrderOperation $operation): array
{
    $kept = incrementalQuantities($operation);
    resolve(OperationCountTally::class)->refresh($operation->id);
    $recounted = incrementalQuantities($operation);
    $operation->fresh()->forceFill(['machine_good_quantity' => $kept[0], 'machine_scrap_quantity' => $kept[1]])->save();

    return $recounted;
}

/**
 * @return list<string> the SQL of what ran
 */
function incrementalQueries(callable $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $queries;
}

it('adds each batch in SQL without summing the rows again, and equals a fresh recount after three batches', function (): void {
    $operation = incrementalOperation();
    $rig = incrementalDevice($operation, [
        SignalRole::GoodCount->value => ['mode' => 'cumulative', 'rollover_max' => 1000],
        SignalRole::ScrapCount->value => ['mode' => 'delta'],
        SignalRole::TotalCount->value => ['mode' => 'cumulative'],
    ]);

    incrementalFeed($rig, $operation, ['good_count=100@08:00:00', 'total_count=200@08:00:00', 'good_count=130@08:01:00', 'scrap_count=2@08:01:00', 'total_count=232@08:01:00']);
    expect(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));

    $queries = incrementalQueries(static function () use ($rig, $operation): void {
        incrementalFeed($rig, $operation, ['good_count=990@08:02:00', 'scrap_count=1@08:02:00', 'total_count=1093@08:02:00', 'good_count=5@08:03:00', 'total_count=1109@08:03:00']);
        incrementalFeed($rig, $operation, ['good_count=40@08:04:00', 'scrap_count=3@08:04:00', 'total_count=1147@08:04:00']);
    });

    $sums = array_filter($queries, static fn (string $sql): bool => str_contains(mb_strtolower($sql), 'sum('));
    $increments = array_filter($queries, static fn (string $sql): bool => str_contains(mb_strtolower(str_replace(['"', '`', '[', ']'], '', $sql)), 'machine_good_quantity = machine_good_quantity + '));

    expect($sums)->toBe([])
        ->and($increments)->toHaveCount(2)
        ->and(incrementalQuantities($operation))->toBe([941.0, 6.0])
        ->and(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));
});

it('equals a fresh recount for a device that counts no good pieces, whose good pieces are its total minus its scrap', function (): void {
    $operation = incrementalOperation();
    $rig = incrementalDevice($operation, [SignalRole::ScrapCount->value => ['mode' => 'delta'], SignalRole::TotalCount->value => ['mode' => 'cumulative']]);

    foreach ([['total_count=10@08:00:00', 'scrap_count=4@08:00:00'], ['total_count=12@08:01:00', 'scrap_count=1@08:01:00'], ['total_count=50@08:02:00']] as $batch) {
        incrementalFeed($rig, $operation, $batch);

        expect(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));
    }

    expect(incrementalQuantities($operation))->toBe([35.0, 5.0]);
});

it('equals a fresh recount while the total counts before the good counter has counted its first piece', function (): void {
    $operation = incrementalOperation();
    $rig = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'cumulative'], SignalRole::TotalCount->value => ['mode' => 'cumulative']]);

    foreach ([['good_count=0@08:00:00', 'total_count=0@08:00:00'], ['total_count=20@08:01:00'], ['good_count=15@08:02:00', 'total_count=22@08:02:00'], ['good_count=18@08:03:00']] as $batch) {
        incrementalFeed($rig, $operation, $batch);

        expect(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));
    }
});

it('equals a fresh recount when a late sample lowers the good pieces of the row after it, and across two devices', function (): void {
    $operation = incrementalOperation();
    $first = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'cumulative']]);
    $second = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'delta'], SignalRole::ScrapCount->value => ['mode' => 'delta']]);

    incrementalFeed($first, $operation, ['good_count=100@08:00:00', 'good_count=150@08:02:00']);
    incrementalFeed($second, $operation, ['good_count=7@08:00:30', 'scrap_count=2@08:00:30']);
    incrementalFeed($first, $operation, ['good_count=140@08:01:00']);
    incrementalFeed($second, $operation, ['good_count=3@08:01:30']);

    expect(incrementalQuantities($operation))->toBe([60.0, 2.0])
        ->and(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));
});

it('announces the target once, on the batch whose addition reaches it', function (): void {
    Event::fake([OperationTargetReached::class]);
    $operation = incrementalOperation(50);
    $rig = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'delta']]);

    incrementalFeed($rig, $operation, ['good_count=30@08:00:00']);
    Event::assertNotDispatched(OperationTargetReached::class);

    incrementalFeed($rig, $operation, ['good_count=25@08:01:00']);
    incrementalFeed($rig, $operation, ['good_count=5@08:02:00']);

    Event::assertDispatchedTimes(OperationTargetReached::class, 1);
    Event::assertDispatched(OperationTargetReached::class, static fn (OperationTargetReached $event): bool => $event->production_order_operation_id === $operation->id && $event->good === 55.0 && $event->planned === 50.0);
    expect($operation->fresh()->target_reached_at)->not->toBeNull();
});

it('adds fractional pieces as the count columns store them, four decimals, so the addition equals a recount', function (): void {
    $operation = incrementalOperation();
    $rig = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'delta'], SignalRole::ScrapCount->value => ['mode' => 'delta']]);

    incrementalFeed($rig, $operation, ['good_count=0.00005@08:00:00']);
    incrementalFeed($rig, $operation, ['good_count=0.00005@08:01:00', 'scrap_count=0.33335@08:01:00', 'good_count=0.00005@08:02:00', 'good_count=0.00005@08:03:00', 'scrap_count=0.33335@08:03:00']);

    expect(incrementalQuantities($operation))->toBe([0.0004, 0.6668])
        ->and(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));
});

it('rounds a cumulative fractional sample before comparing it, so no false reset and the same rows in any order', function (): void {
    $operation = incrementalOperation();
    $rig = incrementalDevice($operation, [SignalRole::GoodCount->value => ['mode' => 'cumulative']]);

    // 0.00005 is stored as 0.0001; 0.00007 is 0.0001 as well: no piece, not a reset that counts 0.0001 again.
    incrementalFeed($rig, $operation, ['good_count=0@07:59:00', 'good_count=0.00005@08:00:00', 'good_count=0.00007@08:01:00']);

    expect(Laraplate\MES\Models\MachineCount::query()->orderBy('ts')->pluck('good')->map(static fn (string $good): float => (float) $good)->all())->toBe([0.0, 0.0001, 0.0])
        ->and(incrementalQuantities($operation))->toBe([0.0001, 0.0])
        ->and(incrementalQuantities($operation))->toBe(incrementalRecounted($operation));

    // A late 0.00005 between stored 0 and 0.0002 gives the same rows whether it arrives before or after them.
    $stored = ['good_count=0@09:00:00', 'good_count=0.0002@09:02:00'];
    $late = ['good_count=0.00005@09:01:00'];
    $rows = [];

    foreach ([[$stored, $late], [$late, $stored]] as $batches) {
        Laraplate\MES\Models\MachineCount::query()->where('ts', '>=', '2026-10-05 09:00:00')->delete();

        foreach ($batches as $batch) {
            incrementalFeed($rig, $operation, $batch);
        }

        $rows[] = Laraplate\MES\Models\MachineCount::query()->where('ts', '>=', '2026-10-05 09:00:00')->orderBy('ts')->get()
            ->map(static fn (Laraplate\MES\Models\MachineCount $row): array => [$row->ts->format('H:i:s'), (float) $row->good, (float) $row->raw_value])->all();
    }

    expect($rows[1])->toBe($rows[0])
        ->and($rows[0])->toBe([['09:00:00', 0.0, 0.0], ['09:01:00', 0.0001, 0.0001], ['09:02:00', 0.0001, 0.0002]]);
});
