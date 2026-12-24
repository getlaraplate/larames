<?php

declare(strict_types=1);

namespace Laraplate\MES\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Laraplate\MES\Enums\MachineMessageStatus;
use Laraplate\MES\Models\MachineMessage;

/**
 * Puts the stored messages of a source received in a range back to pending and queues one
 * {@see ProcessMachineMessageJob} per message, oldest first, as the request used to do inline.
 *
 * Reads `chunkSize` messages at a time by keyset on `(received_at, id)`, so the order is exact across chunks. A run
 * stops after `maxChunks` chunks or `TIME_BUDGET_SECONDS` seconds, under the MES supervisor timeout, and queues the
 * next run with the keyset cursor in its payload: a retry resumes from the cursor it was given and no finished chunk
 * is redone, and nothing is cached, so reprocessing the same range again starts from the beginning. A chunk
 * interrupted midway is redone whole, which is harmless since each message has its own unique reprocess job.
 *
 * The runs of a source and range never overlap (`WithoutOverlapping`, released and retried, never dropped) and a
 * second request for the same range while one is queued or running queues nothing: the unique lock is held until a
 * run starts and the overlap lock while it runs.
 */
final class ReprocessMachineMessagesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int CHUNK_SIZE = 500;

    public const int TIME_BUDGET_SECONDS = 50;

    public int $tries = 0;

    public int $maxExceptions = 3;

    /**
     * Below the 90 s `retry_after` of the database queue, so a run is never picked up again while it still runs.
     */
    public int $timeout = 85;

    /**
     * Seconds the per-range unique lock outlives a crashed worker.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $sourceId,
        public readonly string $from,
        public readonly string $to,
        public readonly ?string $afterReceivedAt = null,
        public readonly int $afterId = 0,
        public readonly int $maxChunks = 40,
        public readonly int $chunkSize = self::CHUNK_SIZE,
    ) {
        $this->onConnection(config()->string('mes.queue.connection'));
        $this->onQueue(config()->string('mes.queue.name'));
    }

    /**
     * Whether a run of the source and range is queued or running, read from the two locks that guard it.
     */
    public static function isActiveFor(int $sourceId, string $from, string $to): bool
    {
        $job = new self($sourceId, $from, $to);
        $overlap_key = new WithoutOverlapping($job->uniqueId())->getLockKey($job);

        foreach ([$overlap_key, UniqueLock::getKey($job)] as $key) {
            $lock = Cache::lock($key, 1);

            if (! $lock->get()) {
                return true;
            }

            $lock->release();
        }

        return false;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping($this->uniqueId())->releaseAfter(10)->expireAfter(self::TIME_BUDGET_SECONDS + 60)];
    }

    public function uniqueId(): string
    {
        return "{$this->sourceId}:{$this->from}:{$this->to}";
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(): void
    {
        $cursor = $this->afterReceivedAt === null ? null : [$this->afterReceivedAt, $this->afterId];
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;

        for ($chunks = 0; $chunks < $this->maxChunks; $chunks++) {
            $messages = $this->chunkAfter($cursor);

            if ($messages === []) {
                return;
            }

            $ids = array_map(static fn (array $message): int => $message['id'], $messages);

            MachineMessage::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $ids)
                ->update(['status' => MachineMessageStatus::Pending->value, 'error' => null]);

            foreach ($messages as $message) {
                ProcessMachineMessageJob::dispatch($message['id'], $message['source_id'], true);
            }

            if ($this->chunkSize > count($messages)) {
                return;
            }

            $last = $messages[array_key_last($messages)];
            $cursor = [$last['received_at'], $last['id']];

            if ($deadline <= microtime(true)) {
                break;
            }
        }

        self::dispatch($this->sourceId, $this->from, $this->to, $cursor[0], $cursor[1], $this->maxChunks, $this->chunkSize);
    }

    /**
     * @param  array{0: string, 1: int}|null  $cursor
     * @return list<array{id: int, source_id: int, received_at: string}>
     */
    private function chunkAfter(?array $cursor): array
    {
        return MachineMessage::query()
            ->withoutGlobalScopes()
            ->where('source_id', $this->sourceId)
            ->whereBetween('received_at', [$this->from, $this->to])
            ->when($cursor !== null, static function (Builder $query) use ($cursor): void {
                [$received_at, $id] = $cursor;

                $query->where(static function (Builder $query) use ($received_at, $id): void {
                    $query->where('received_at', '>', $received_at)
                        ->orWhere(static function (Builder $query) use ($received_at, $id): void {
                            $query->where('received_at', $received_at)->where('id', '>', $id);
                        });
                });
            })
            ->orderBy('received_at')
            ->orderBy('id')
            ->limit($this->chunkSize)
            ->toBase()
            ->get(['id', 'source_id', 'received_at'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'source_id' => (int) $row->source_id,
                'received_at' => (string) $row->received_at,
            ])
            ->values()
            ->all();
    }
}
