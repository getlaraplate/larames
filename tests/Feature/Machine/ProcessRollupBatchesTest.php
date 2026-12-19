<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laraplate\MES\Enums\SampleQuality;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Machine\Process\ProcessSample as ProcessSampleData;
use Laraplate\MES\Machine\Process\ProcessValueStore;
use Laraplate\MES\Machine\Process\RelationalProcessValueStore;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\ProcessAggregate;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
    Carbon::setTestNow('2026-10-05 12:00:30');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function batchSignal(): MachineSignal
{
    $device = MachineDevice::factory()->create();

    return MachineSignal::factory()->create(['device_id' => $device->id, 'role' => SignalRole::ProcessValue->value, 'config' => []]);
}

function batchSample(MachineSignal $signal, string $time, float $value): ProcessSampleData
{
    $device = $signal->device;

    return new ProcessSampleData((int) $device->company_id, $signal->id, $device->id, (int) $device->work_center_id, null, CarbonImmutable::parse("2026-10-05 {$time}", config()->string('app.timezone')), $value, SampleQuality::Good);
}

it('claims 500 dirty minutes in committed batches of 50 and rebuilds the same values', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $samples = [];

    for ($minute = 0; $minute < 500; $minute++) {
        $samples[] = batchSample($signal, sprintf('%02d:%02d:10', intdiv($minute, 60), $minute % 60), (float) $minute);
    }

    $store->write($samples);
    expect(DB::table('mes_process_dirty_buckets')->count())->toBe(500);

    $begun = 0;
    Event::listen(TransactionBeginning::class, static function () use (&$begun): void {
        $begun++;
    });

    expect($store->rollup(500))->toBe(500)
        ->and($begun)->toBeGreaterThanOrEqual(10)
        ->and(DB::table('mes_process_dirty_buckets')->count())->toBe(0)
        ->and(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(500);

    $minute = ProcessAggregate::query()->where('resolution', '1m')->orderBy('bucket_start')->get()->get(125);
    expect($minute->bucket_start->format('H:i:s'))->toBe('02:05:00')
        ->and((float) $minute->min)->toBe(125.0)
        ->and((float) $minute->last)->toBe(125.0)
        ->and($minute->count)->toBe(1);

    $hour = ProcessAggregate::query()->where('resolution', '1h')->orderBy('bucket_start')->first();
    expect($hour->bucket_start->format('H:i:s'))->toBe('00:00:00')
        ->and((float) $hour->min)->toBe(0.0)
        ->and((float) $hour->max)->toBe(59.0)
        ->and((float) $hour->avg)->toBe(29.5)
        ->and((float) $hour->last)->toBe(59.0)
        ->and($hour->count)->toBe(60)
        ->and(ProcessAggregate::query()->where('resolution', '1h')->count())->toBe(9);
});

it('reads the raw samples of a batch with two statements, not three per minute', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $store->write(array_map(static fn (int $minute): ProcessSampleData => batchSample($signal, sprintf('08:%02d:10', $minute), (float) $minute), range(0, 29)));

    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'mes_process_samples')) {
            $reads++;
        }
    });

    $store->rollup();

    expect($reads)->toBe(2);
});

it('leaves the minute still open to a later run without losing its samples', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $store->write([batchSample($signal, '11:59:10', 5), batchSample($signal, '12:00:10', 10)]);

    expect($store->hasPendingRollup())->toBeTrue()
        ->and($store->rollup())->toBe(1)
        ->and(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(1)
        ->and(DB::table('mes_process_dirty_buckets')->count())->toBe(1)
        ->and($store->hasPendingRollup())->toBeFalse()
        ->and($store->rollup())->toBe(0);

    // A sample of the open minute that arrives after the first run.
    $store->write([batchSample($signal, '12:00:40', 30)]);
    Carbon::setTestNow('2026-10-05 12:01:05');

    expect($store->hasPendingRollup())->toBeTrue()
        ->and($store->rollup())->toBe(1)
        ->and(DB::table('mes_process_dirty_buckets')->count())->toBe(0);

    $minute = ProcessAggregate::query()->where('resolution', '1m')->where('bucket_start', '2026-10-05 12:00:00.000')->sole();
    expect((float) $minute->min)->toBe(10.0)
        ->and((float) $minute->max)->toBe(30.0)
        ->and((float) $minute->last)->toBe(30.0)
        ->and($minute->count)->toBe(2);
});

it('aggregates multi-sample minutes with bad samples in the database: min, max, avg, last, bad excluded, all-bad minute dropped', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $bad = static function (MachineSignal $signal, string $time, float $value): ProcessSampleData {
        $sample = batchSample($signal, $time, $value);

        return new ProcessSampleData($sample->company_id, $sample->signal_id, $sample->device_id, $sample->work_center_id, null, $sample->ts, $value, SampleQuality::Bad);
    };

    $store->write([
        batchSample($signal, '08:00:10', 10), batchSample($signal, '08:00:20', 30), $bad($signal, '08:00:30', 999), batchSample($signal, '08:00:40', 11), $bad($signal, '08:00:50', -999),
        $bad($signal, '08:01:10', 7), $bad($signal, '08:01:20', 8),
        batchSample($signal, '08:02:05', 4),
    ]);
    $store->rollup();

    $minutes = ProcessAggregate::query()->where('resolution', '1m')->orderBy('bucket_start')->get();
    expect($minutes)->toHaveCount(2);

    $first = $minutes[0];
    expect($first->bucket_start->format('H:i:s'))->toBe('08:00:00')
        ->and((float) $first->min)->toBe(10.0)
        ->and((float) $first->max)->toBe(30.0)
        ->and((float) $first->avg)->toBe(17.0)
        ->and((float) $first->last)->toBe(11.0)
        ->and($first->count)->toBe(3)
        ->and($minutes[1]->bucket_start->format('H:i:s'))->toBe('08:02:00')
        ->and((float) $minutes[1]->last)->toBe(4.0);

    $hour = ProcessAggregate::query()->where('resolution', '1h')->sole();
    expect($hour->count)->toBe(4)
        ->and((float) $hour->min)->toBe(4.0)
        ->and((float) $hour->last)->toBe(4.0);
});

it('drops the aggregate of a minute that has only bad samples left', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $store->write([batchSample($signal, '08:00:10', 10)]);
    $store->rollup();
    expect(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(1);

    DB::table('mes_process_samples')->update(['quality' => SampleQuality::Bad->value]);
    DB::table('mes_process_dirty_buckets')->insert(['company_id' => $signal->company_id, 'signal_id' => $signal->id, 'bucket_start' => '2026-10-05 08:00:00.000', 'marked_at' => '2026-10-05 12:00:00.000']);

    expect($store->rollup())->toBe(1)
        ->and(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(0);
});

it('places a timestamp in its minute whatever form the driver gives it back in', function (string $timestamp): void {
    $store = resolve(RelationalProcessValueStore::class);

    expect(new ReflectionMethod($store, 'bucketOf')->invoke($store, $timestamp))->toBe('2026-10-05 08:00:00.000');
})->with(['2026-10-05 08:00:10', '2026-10-05 08:00:10.000', '2026-10-05 08:00:10.123456', '2026-10-05T08:00:59']);
