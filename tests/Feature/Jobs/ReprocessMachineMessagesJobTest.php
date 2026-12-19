<?php

declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laraplate\MES\Enums\MachineMessageStatus;
use Laraplate\MES\Jobs\ProcessMachineMessageJob;
use Laraplate\MES\Jobs\ReprocessMachineMessagesJob;
use Laraplate\MES\Machine\MachineMessageReprocessor;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(fn () => MesTestHelpers::makeCompany());

it('pushes one job for a range and puts nothing back to pending in the request', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();
    MachineMessage::factory()->processed()->count(3)->create(['source_id' => $source->id, 'received_at' => '2026-10-05 10:00:00']);

    $count = resolve(MachineMessageReprocessor::class)->reprocessRange($source, Carbon::parse('2026-10-05 00:00:00'), Carbon::parse('2026-10-05 23:59:59'));

    expect($count)->toBe(3);
    Queue::assertPushed(ReprocessMachineMessagesJob::class, 1);
    Queue::assertNotPushed(ProcessMachineMessageJob::class);
    expect(MachineMessage::query()->where('status', MachineMessageStatus::Pending->value)->count())->toBe(0);
});

it('queues no job for an empty range', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();

    $count = resolve(MachineMessageReprocessor::class)->reprocessRange($source, Carbon::parse('2026-10-05 00:00:00'), Carbon::parse('2026-10-05 23:59:59'));

    expect($count)->toBe(0);
    Queue::assertNothingPushed();
});

it('is unique per source and range and stays below the supervisor timeout', function (): void {
    $job = new ReprocessMachineMessagesJob(7, '2026-10-05 00:00:00', '2026-10-05 23:59:59');

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->not->toBe((new ReprocessMachineMessagesJob(8, '2026-10-05 00:00:00', '2026-10-05 23:59:59'))->uniqueId())
        ->and($job->timeout)->toBeLessThan(120)
        ->and($job->uniqueFor)->toBeGreaterThanOrEqual(3600);
});

it('reprocesses 1,200 messages oldest first with 3 selects and 3 updates', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();
    $rows = [];

    foreach (range(1, 1200) as $i) {
        $rows[] = MachineMessage::factory()->processed()->make([
            'source_id' => $source->id,
            'message_id' => 'bulk-' . $i,
            'received_at' => Carbon::parse('2026-10-05 12:00:00')->subSeconds($i),
            'error' => 'old error',
        ])->getAttributes();
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        MachineMessage::query()->withoutGlobalScopes()->insert($chunk);
    }

    $expected = MachineMessage::query()->where('source_id', $source->id)->orderBy('received_at')->orderBy('id')->pluck('id')->all();

    DB::enableQueryLog();
    (new ReprocessMachineMessagesJob($source->id, '2026-10-05 00:00:00', '2026-10-05 23:59:59'))->handle();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->filter(static fn (string $sql): bool => str_starts_with($sql, 'select'))->count())->toBe(3)
        ->and($queries->filter(static fn (string $sql): bool => str_starts_with($sql, 'update'))->count())->toBe(3);

    $order = Queue::pushed(ProcessMachineMessageJob::class)->map(static fn (ProcessMachineMessageJob $job): int => $job->machine_message_id)->all();

    expect($order)->toBe($expected)
        ->and(MachineMessage::query()->where('status', MachineMessageStatus::Pending->value)->whereNull('error')->count())->toBe(1200);
    Queue::assertPushed(ProcessMachineMessageJob::class, static fn (ProcessMachineMessageJob $job): bool => $job->reprocess === true);
});

it('resumes after the cursor of its payload and never redoes a finished chunk', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();
    $messages = collect(range(1, 4))->map(static fn (int $i): MachineMessage => MachineMessage::factory()->processed()->create(['source_id' => $source->id, 'received_at' => Carbon::parse('2026-10-05 10:00:00')->addMinutes($i)]));
    $job = new ReprocessMachineMessagesJob($source->id, '2026-10-05 00:00:00', '2026-10-05 23:59:59', $messages[1]->getRawOriginal('received_at'), $messages[1]->id);

    $job->handle();

    expect(Queue::pushed(ProcessMachineMessageJob::class)->map(static fn (ProcessMachineMessageJob $queued): int => $queued->machine_message_id)->all())->toBe([$messages[2]->id, $messages[3]->id]);
    Queue::assertNotPushed(ReprocessMachineMessagesJob::class);
});

it('completes a range larger than its chunk budget across several dispatches, each message once, oldest first', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();
    $expected = collect(range(1, 5))->map(static fn (int $i): int => MachineMessage::factory()->processed()->create(['source_id' => $source->id, 'received_at' => Carbon::parse('2026-10-05 10:00:00')->addMinutes(6 - $i)])->id)->reverse()->values()->all();

    $job = new ReprocessMachineMessagesJob($source->id, '2026-10-05 00:00:00', '2026-10-05 23:59:59', maxChunks: 1, chunkSize: 2);
    $runs = 0;

    while ($job !== null) {
        Cache::lock(UniqueLock::getKey($job))->forceRelease();
        $job->handle();
        $runs++;
        $successors = Queue::pushed(ReprocessMachineMessagesJob::class);
        $job = $runs <= $successors->count() ? $successors->last() : null;
    }

    expect($runs)->toBe(3)
        ->and(Queue::pushed(ProcessMachineMessageJob::class)->map(static fn (ProcessMachineMessageJob $queued): int => $queued->machine_message_id)->all())->toBe($expected);
});

it('keeps the order and loses none when more messages than a chunk share one received_at', function (): void {
    Queue::fake();
    $source = MachineSource::factory()->create();
    $rows = [];

    foreach (range(1, 520) as $i) {
        $rows[] = MachineMessage::factory()->processed()->make(['source_id' => $source->id, 'message_id' => 'tie-' . $i, 'received_at' => '2026-10-05 10:00:00'])->getAttributes();
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        MachineMessage::query()->withoutGlobalScopes()->insert($chunk);
    }

    (new ReprocessMachineMessagesJob($source->id, '2026-10-05 00:00:00', '2026-10-05 23:59:59'))->handle();

    $pushed = Queue::pushed(ProcessMachineMessageJob::class)->map(static fn (ProcessMachineMessageJob $queued): int => $queued->machine_message_id)->all();

    expect($pushed)->toHaveCount(520)
        ->and($pushed)->toBe(MachineMessage::query()->where('source_id', $source->id)->orderBy('id')->pluck('id')->all());
});

it('reports a range as active while its unique or its overlap lock is held', function (): void {
    $source = MachineSource::factory()->create();
    $reprocessor = resolve(MachineMessageReprocessor::class);
    $from = Carbon::parse('2026-10-05 00:00:00');
    $to = Carbon::parse('2026-10-05 23:59:59');
    $job = new ReprocessMachineMessagesJob($source->id, $from->toDateTimeString(), $to->toDateTimeString());

    expect($reprocessor->isReprocessingRange($source, $from, $to))->toBeFalse();

    $unique = Cache::lock(UniqueLock::getKey($job), 60);
    $unique->get();
    expect($reprocessor->isReprocessingRange($source, $from, $to))->toBeTrue();
    $unique->release();

    $overlap = Cache::lock((new WithoutOverlapping($job->uniqueId()))->getLockKey($job), 60);
    $overlap->get();
    expect($reprocessor->isReprocessingRange($source, $from, $to))->toBeTrue();
    $overlap->release();

    expect($reprocessor->isReprocessingRange($source, $from, $to))->toBeFalse();
});

it('chains its runs through the unique-until-processing and overlap guards', function (): void {
    $job = new ReprocessMachineMessagesJob(1, '2026-10-05 00:00:00', '2026-10-05 23:59:59');

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->middleware()[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->getTimestamp());
});
