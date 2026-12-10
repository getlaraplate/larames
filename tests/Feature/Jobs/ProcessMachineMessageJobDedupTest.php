<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Modules\MES\Jobs\ProcessMachineMessageJob;
use Modules\MES\Machine\MachineMessageProcessor;
use Modules\MES\Machine\MachineWatchdog;
use Modules\MES\Models\MachineMessage;
use Modules\MES\Tests\Support\MesTestHelpers;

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
        ->handle(resolve(Modules\MES\Machine\Normalizers\NormalizerRegistry::class), $processor);

    $processor->shouldNotHaveReceived('process');
    expect($message->fresh()->attempts)->toBe($attempts);
});

it('no longer expires after two hours', function (): void {
    expect(method_exists(ProcessMachineMessageJob::class, 'retryUntil'))->toBeFalse();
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
