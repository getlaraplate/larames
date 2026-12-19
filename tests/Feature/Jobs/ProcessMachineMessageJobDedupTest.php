<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laraplate\MES\Jobs\ProcessMachineMessageJob;
use Laraplate\MES\Machine\MachineMessageProcessor;
use Laraplate\MES\Machine\MachineWatchdog;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
});

it('queues one job per pending message however many times it is dispatched', function (): void {
    Queue::fake();
    $message = MachineMessage::factory()->create();

    ProcessMachineMessageJob::dispatch($message->id, $message->source_id);
    ProcessMachineMessageJob::dispatch($message->id, $message->source_id);

    expect(new ProcessMachineMessageJob($message->id, $message->source_id))->toBeInstanceOf(ShouldBeUnique::class);
    Queue::assertPushed(ProcessMachineMessageJob::class, 1);
});

it('does not process an already processed message again unless reprocessing', function (): void {
    $message = MachineMessage::factory()->processed()->create();
    $processor = Mockery::spy(MachineMessageProcessor::class);
    $attempts = $message->attempts;

    resolve(ProcessMachineMessageJob::class, ['machine_message_id' => $message->id, 'source_id' => $message->source_id])
        ->handle(resolve(Laraplate\MES\Machine\Normalizers\NormalizerRegistry::class), $processor);

    $processor->shouldNotHaveReceived('process');
    expect($message->fresh()->attempts)->toBe($attempts);
});

it('keeps retrying for the configured window, 24 hours by default', function (): void {
    $job = new ProcessMachineMessageJob(1, 2);

    expect($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(1439)->getTimestamp());

    config(['mes.machine.retry_until_minutes' => 60]);

    expect($job->retryUntil()->getTimestamp())->toBeLessThan(now()->addMinutes(61)->getTimestamp());
});

it('processes a processed message again when it is a reprocess', function (): void {
    $payload = json_encode([
        'protocol' => 'laraplate-machine/1',
        'message_id' => 'reprocess-1',
        'source_seq' => 1,
        'sent_at' => now()->toIso8601ZuluString('millisecond'),
        'devices' => [['device' => 'press-07', 'type' => 'data', 'samples' => []]],
    ], JSON_THROW_ON_ERROR);
    $message = MachineMessage::factory()->processed()->create(['payload' => $payload]);
    $processor = Mockery::spy(MachineMessageProcessor::class);

    resolve(ProcessMachineMessageJob::class, ['machine_message_id' => $message->id, 'source_id' => $message->source_id, 'reprocess' => true])
        ->handle(resolve(Laraplate\MES\Machine\Normalizers\NormalizerRegistry::class), $processor);

    $processor->shouldHaveReceived('process')->once();
});

it('queues a reprocess even while a normal job of the same message holds its unique lock', function (): void {
    Queue::fake();
    $message = MachineMessage::factory()->create();

    ProcessMachineMessageJob::dispatch($message->id, $message->source_id);
    ProcessMachineMessageJob::dispatch($message->id, $message->source_id, true);
    ProcessMachineMessageJob::dispatch($message->id, $message->source_id, true);

    Queue::assertPushed(ProcessMachineMessageJob::class, 2);
    Queue::assertPushed(ProcessMachineMessageJob::class, static fn (ProcessMachineMessageJob $job): bool => $job->reprocess);
});

it('selects only the columns it needs when the watchdog requeues stale messages', function (): void {
    Queue::fake();
    Carbon::setTestNow('2026-10-05 12:00:00');
    MachineMessage::factory()->create(['received_at' => '2026-10-05 11:50:00']);
    $connection = new MachineMessage()->getConnection();
    $connection->enableQueryLog();

    resolve(MachineWatchdog::class)->sweep();

    $queries = collect($connection->getQueryLog())->pluck('query')->filter(static fn (string $sql): bool => str_contains($sql, 'machine_messages'));
    $connection->disableQueryLog();
    Carbon::setTestNow();

    expect($queries->contains(static fn (string $sql): bool => str_contains($sql, '"id", "source_id" from') || str_contains($sql, '`id`, `source_id` from')))->toBeTrue()
        ->and($queries->contains(static fn (string $sql): bool => str_contains($sql, 'payload')))->toBeFalse();
});
