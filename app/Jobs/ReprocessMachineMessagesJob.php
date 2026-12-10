<?php

declare(strict_types=1);

namespace Modules\MES\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Modules\MES\Enums\MachineMessageStatus;
use Modules\MES\Models\MachineMessage;

/**
 * Puts the stored messages of a source received in a range back to pending and queues one
 * {@see ProcessMachineMessageJob} per message, oldest first, as the request used to do inline.
 *
 * Reads `chunkSize` messages at a time by keyset on `(received_at, id)`, so the order is exact across chunks. The
 * cursor is cached after each chunk is committed and dispatched: a retry resumes after it and never redoes a
 * finished chunk, and a chunk interrupted midway is redone whole, which is harmless since each message has its own
 * unique reprocess job. One at a time per source and range. The timeout stays below the MES supervisor one.
 */
final class ReprocessMachineMessagesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int CHUNK_SIZE = 500;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 100;

    /**
     * Seconds the per-range lock outlives a crashed worker.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $sourceId,
        public readonly string $from,
        public readonly string $to,
    ) {
        $this->onConnection(config()->string('mes.queue.connection'));
        $this->onQueue(config()->string('mes.queue.name'));
    }

    public function uniqueId(): string
    {
        return "{$this->sourceId}:{$this->from}:{$this->to}";
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function handle(): void
    {
        $cursor = Cache::get($this->cursorKey());
        $cursor = is_array($cursor) && isset($cursor[0], $cursor[1]) ? [(string) $cursor[0], (int) $cursor[1]] : null;

        while (true) {
            $messages = $this->chunkAfter($cursor);

            if ($messages === []) {
                break;
            }

            $ids = array_map(static fn (array $message): int => $message['id'], $messages);

            MachineMessage::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $ids)
                ->update(['status' => MachineMessageStatus::Pending->value, 'error' => null]);

            foreach ($messages as $message) {
                ProcessMachineMessageJob::dispatch($message['id'], $message['source_id'], true);
            }

            $last = $messages[array_key_last($messages)];
            $cursor = [$last['received_at'], $last['id']];
            Cache::put($this->cursorKey(), $cursor, now()->addDay());

            if (count($messages) < self::CHUNK_SIZE) {
                break;
            }
        }

        Cache::forget($this->cursorKey());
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
            ->limit(self::CHUNK_SIZE)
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

    private function cursorKey(): string
    {
        return 'mes.reprocess_range.cursor:' . $this->uniqueId();
    }
}
