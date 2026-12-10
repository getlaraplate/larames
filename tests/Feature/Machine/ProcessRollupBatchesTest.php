<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\MES\Enums\SampleQuality;
use Modules\MES\Enums\SignalRole;
use Modules\MES\Machine\Process\ProcessSample as ProcessSampleData;
use Modules\MES\Machine\Process\ProcessValueStore;
use Modules\MES\Models\MachineDevice;
use Modules\MES\Models\MachineSignal;
use Modules\MES\Models\ProcessAggregate;
use Modules\MES\Tests\Support\MesTestHelpers;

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

it('reads the raw samples of a batch once, not once per minute', function (): void {
    $signal = batchSignal();
    $store = resolve(ProcessValueStore::class);
    $store->write(array_map(static fn (int $minute): ProcessSampleData => batchSample($signal, sprintf('08:%02d:10', $minute), (float) $minute), range(0, 29)));

    $reads = 0;
    DB::listen(static function ($query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'mes_process_samples')) {
            $reads++;
        }
    });

    $store->rollup();

    expect($reads)->toBe(1);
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
