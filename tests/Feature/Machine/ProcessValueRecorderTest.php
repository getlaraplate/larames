<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laraplate\MES\Enums\MachineMessageStatus;
use Laraplate\MES\Enums\SampleQuality;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Events\ProcessValuesSampled;
use Laraplate\MES\Jobs\ProcessMachineMessageJob;
use Laraplate\MES\Listeners\ProcessValueRecorder;
use Laraplate\MES\Machine\Data\NormalizedSample;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\ProcessAggregate;
use Laraplate\MES\Models\ProcessSample;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
    Carbon::setTestNow('2026-10-05 12:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{device: MachineDevice, signal: MachineSignal}
 */
function processRig(): array
{
    $device = MachineDevice::factory()->create();

    return ['device' => $device, 'signal' => MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'temp', 'role' => SignalRole::ProcessValue->value, 'config' => []])];
}

/**
 * @param  array{device: MachineDevice, signal: MachineSignal}  $rig
 * @param  list<ResolvedSample>  $samples
 */
function handleProcess(array $rig, array $samples): void
{
    $device = $rig['device'];
    resolve(ProcessValueRecorder::class)->handle(new ProcessValuesSampled((int) $device->company_id, $device->id, (int) $device->work_center_id, $samples));
}

function processSampleOf(array $rig, string $time, int|float|string $value, SampleQuality $quality = SampleQuality::Good, ?int $operation_id = null, ?MachineSignal $signal = null): ResolvedSample
{
    $signal ??= $rig['signal'];

    return new ResolvedSample($rig['device'], $signal, new NormalizedSample('d', $signal->key, CarbonImmutable::parse("2026-10-05 {$time}", config()->string('app.timezone')), $value, $quality), $operation_id);
}

it('stores the samples with their operation and quality and marks their minutes', function (): void {
    $rig = processRig();
    $operation = ProductionOrderOperation::factory()->create();

    handleProcess($rig, [processSampleOf($rig, '08:00:10', 71.5, operation_id: $operation->id), processSampleOf($rig, '08:00:40', 72, SampleQuality::Uncertain), processSampleOf($rig, '08:01:10', 73)]);

    $rows = ProcessSample::query()->orderBy('ts')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows[0]->production_order_operation_id)->toBe($operation->id)
        ->and((float) $rows[0]->value)->toBe(71.5)
        ->and($rows[1]->quality)->toBe(SampleQuality::Uncertain)
        ->and(DB::table('mes_process_dirty_buckets')->count())->toBe(2);
});

it('ignores reference samples and values that are not numbers', function (): void {
    $rig = processRig();
    $reference = MachineSignal::factory()->create(['device_id' => $rig['device']->id, 'key' => 'order', 'role' => SignalRole::OrderReference->value, 'config' => []]);

    handleProcess($rig, [processSampleOf($rig, '08:00:10', 'PO-1', signal: $reference), processSampleOf($rig, '08:00:20', 'hot'), processSampleOf($rig, '08:00:30', '42.5')]);

    expect(ProcessSample::query()->count())->toBe(1)
        ->and((float) ProcessSample::query()->sole()->value)->toBe(42.5);
});

it('stores the same rows and marks when the same samples arrive twice', function (): void {
    $rig = processRig();
    $samples = [processSampleOf($rig, '08:00:10', 10), processSampleOf($rig, '08:00:20', 20)];

    handleProcess($rig, $samples);
    $once = [ProcessSample::query()->orderBy('id')->get()->toArray(), DB::table('mes_process_dirty_buckets')->orderBy('id')->get()->toArray()];
    handleProcess($rig, $samples);

    expect([ProcessSample::query()->orderBy('id')->get()->toArray(), DB::table('mes_process_dirty_buckets')->orderBy('id')->get()->toArray()])->toEqual($once);
});

it('does not store a sample older than the raw retention', function (): void {
    $rig = processRig();
    config(['mes.machine.raw_retention_days' => 1]);

    handleProcess($rig, [
        new ResolvedSample($rig['device'], $rig['signal'], new NormalizedSample('d', 'temp', CarbonImmutable::parse('2026-10-03 08:00:00', config()->string('app.timezone')), 10)),
        processSampleOf($rig, '08:00:10', 11),
    ]);

    expect(ProcessSample::query()->count())->toBe(1)
        ->and((float) ProcessSample::query()->sole()->value)->toBe(11.0);
});

it('keeps a bad sample out of the aggregate after the rollup', function (): void {
    $rig = processRig();
    handleProcess($rig, [processSampleOf($rig, '08:00:10', 10), processSampleOf($rig, '08:00:20', 500, SampleQuality::Bad)]);

    $this->artisan('mes:machine-rollup')->assertSuccessful();

    expect(ProcessSample::query()->count())->toBe(2)
        ->and((float) ProcessAggregate::query()->where('resolution', '1m')->sole()->max)->toBe(10.0);
});

it('writes a big message with a number of queries that does not grow with the samples', function (): void {
    $rig = processRig();
    $build = function (int $count) use ($rig): array {
        $samples = [];

        for ($i = 0; $i < $count; $i++) {
            $samples[] = new ResolvedSample($rig['device'], $rig['signal'], new NormalizedSample('d', 'temp', CarbonImmutable::parse('2026-10-05 06:00:00', config()->string('app.timezone'))->addSeconds($i * 3 + ($count > 500 ? 100000 : 0)), (float) $i));
        }

        return $samples;
    };

    DB::enableQueryLog();
    handleProcess($rig, $build(500));
    $small = count(DB::getQueryLog());
    DB::flushQueryLog();
    handleProcess($rig, $build(5000));
    $big = count(DB::getQueryLog());

    expect(ProcessSample::query()->count())->toBe(5500)
        ->and($big)->toBeLessThanOrEqual($small + 30)
        ->and($big)->toBeLessThan(60);
});

it('produces the same rows through the whole pipeline when the message is reprocessed', function (): void {
    $rig = processRig();
    $payload = json_encode([
        'protocol' => 'laraplate-machine/1', 'message_id' => 'proc-1', 'source_seq' => 1, 'sent_at' => '2026-10-05T06:00:00.000Z',
        'devices' => [['device' => $rig['device']->external_id, 'type' => 'data', 'samples' => [
            ['signal' => 'temp', 'ts' => '2026-10-05T06:00:00.000Z', 'value' => 70.5],
            ['signal' => 'temp', 'ts' => '2026-10-05T06:00:30.000Z', 'value' => 71.5],
        ]]],
    ], JSON_THROW_ON_ERROR);
    $message = MachineMessage::factory()->create(['source_id' => $rig['device']->source_id, 'message_id' => 'proc-1', 'payload' => $payload]);

    app()->call([new ProcessMachineMessageJob($message->id, $message->source_id), 'handle']);
    $once = ProcessSample::query()->orderBy('id')->get()->toArray();
    app()->call([new ProcessMachineMessageJob($message->id, $message->source_id, true), 'handle']);

    expect(ProcessSample::query()->orderBy('id')->get()->toArray())->toEqual($once)
        ->and($message->fresh()->status)->toBe(MachineMessageStatus::Processed)
        ->and(ProcessSample::query()->count())->toBe(2);
});

it('rebuilds the marked buckets from the rollup command, which is scheduled every minute without overlapping', function (): void {
    $rig = processRig();
    handleProcess($rig, [processSampleOf($rig, '08:00:10', 10)]);

    $this->artisan('mes:machine-rollup')->expectsOutputToContain('1')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'mes:machine-rollup'));
    expect(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(1)
        ->and($event?->expression)->toBe('* * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->onOneServer)->toBeTrue();
});

it('prunes by the two retentions from the prune command, which is scheduled daily', function (): void {
    $rig = processRig();
    config(['mes.machine.raw_retention_days' => 1, 'mes.machine.minute_aggregate_retention_days' => 2]);
    ProcessSample::factory()->create(['signal_id' => $rig['signal']->id, 'device_id' => $rig['device']->id, 'work_center_id' => $rig['device']->work_center_id, 'ts' => '2026-10-03 08:00:00']);
    ProcessSample::factory()->create(['signal_id' => $rig['signal']->id, 'device_id' => $rig['device']->id, 'work_center_id' => $rig['device']->work_center_id, 'ts' => '2026-10-05 08:00:00']);
    ProcessAggregate::factory()->create(['signal_id' => $rig['signal']->id, 'resolution' => '1m', 'bucket_start' => '2026-10-01 08:00:00']);
    ProcessAggregate::factory()->create(['signal_id' => $rig['signal']->id, 'resolution' => '1m', 'bucket_start' => '2026-10-05 08:00:00']);
    ProcessAggregate::factory()->create(['signal_id' => $rig['signal']->id, 'resolution' => '1h', 'bucket_start' => '2026-10-01 08:00:00']);

    $this->artisan('mes:machine-prune-process-values')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'mes:machine-prune-process-values'));
    expect(ProcessSample::query()->count())->toBe(1)
        ->and(ProcessAggregate::query()->where('resolution', '1m')->count())->toBe(1)
        ->and(ProcessAggregate::query()->where('resolution', '1h')->count())->toBe(1)
        ->and($event?->expression)->toBe('0 0 * * *');
});

it('skips values that cannot be stored in the column, without losing the rest of the message', function (): void {
    $rig = processRig();

    handleProcess($rig, [processSampleOf($rig, '08:00:10', '1e400'), processSampleOf($rig, '08:00:20', 1.0E+15), processSampleOf($rig, '08:00:30', -2.0E+12), processSampleOf($rig, '08:00:40', 5)]);

    expect(ProcessSample::query()->count())->toBe(1)
        ->and((float) ProcessSample::query()->sole()->value)->toBe(5.0);
});

it('rolls up a backlog bigger than one batch in a single run of the command', function (): void {
    $rig = processRig();
    $rows = [];

    for ($i = 0; $i < 1100; $i++) {
        $rows[] = ['company_id' => $rig['signal']->company_id, 'signal_id' => $rig['signal']->id, 'bucket_start' => CarbonImmutable::parse('2026-10-04 06:00:00', config()->string('app.timezone'))->addMinutes($i)->format('Y-m-d H:i:s.v'), 'marked_at' => '2026-10-05 12:00:00.000'];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('mes_process_dirty_buckets')->insert($chunk);
    }

    $this->artisan('mes:machine-rollup')->assertSuccessful();

    expect(DB::table('mes_process_dirty_buckets')->count())->toBe(0);
});

it('prunes in chunks, not with one statement', function (): void {
    $rig = processRig();
    $rows = [];

    for ($i = 0; $i < 2100; $i++) {
        $rows[] = ['company_id' => $rig['signal']->company_id, 'signal_id' => $rig['signal']->id, 'device_id' => $rig['device']->id, 'work_center_id' => $rig['device']->work_center_id, 'ts' => CarbonImmutable::parse('2026-08-01 00:00:00', config()->string('app.timezone'))->addSeconds($i)->format('Y-m-d H:i:s.v'), 'value' => 1, 'quality' => 'good', 'created_at' => '2026-08-01 00:00:00', 'updated_at' => '2026-08-01 00:00:00'];
    }

    foreach (array_chunk($rows, 300) as $chunk) {
        DB::table('mes_process_samples')->insert($chunk);
    }

    DB::enableQueryLog();
    $this->artisan('mes:machine-prune-process-values')->assertSuccessful();
    $deletes = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_starts_with(mb_strtolower($query['query']), 'delete from "mes_process_samples"'))->count();

    expect(ProcessSample::query()->count())->toBe(0)
        ->and($deletes)->toBeGreaterThanOrEqual(2);
});
