<?php

declare(strict_types=1);

namespace Modules\MES\Machine;

use Carbon\CarbonInterface;
use Modules\MES\Enums\MachineMessageStatus;
use Modules\MES\Jobs\ProcessMachineMessageJob;
use Modules\MES\Jobs\ReprocessMachineMessagesJob;
use Modules\MES\Models\MachineMessage;
use Modules\MES\Models\MachineSource;

/**
 * Runs stored messages through the pipeline again, typically after a mapping fix.
 */
final class MachineMessageReprocessor
{
    public function reprocess(MachineMessage $message): MachineMessage
    {
        $message->update(['status' => MachineMessageStatus::Pending->value, 'error' => null]);

        ProcessMachineMessageJob::dispatch($message->id, $message->source_id, true);

        return $message->refresh();
    }

    /**
     * Queues the reprocessing of the messages of a source received in a range, oldest first, in
     * {@see ReprocessMachineMessagesJob}: one job per message, so the per-source serialisation keeps their order.
     *
     * @return int how many messages were queued
     */
    public function reprocessRange(MachineSource $source, CarbonInterface $from, CarbonInterface $to): int
    {
        $range = MachineMessage::query()
            ->withoutGlobalScopes()
            ->where('source_id', $source->id)
            ->whereBetween('received_at', [$from, $to]);
        $count = $range->count();

        if ($count > 0) {
            ReprocessMachineMessagesJob::dispatch($source->id, $from->toDateTimeString(), $to->toDateTimeString());
        }

        return $count;
    }
}
