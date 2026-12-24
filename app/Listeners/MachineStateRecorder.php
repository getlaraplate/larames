<?php

declare(strict_types=1);

namespace Laraplate\MES\Listeners;

use Laraplate\MES\Events\MachineStateObserved;
use Laraplate\MES\Machine\States\MachineDowntimeDeriver;
use Laraplate\MES\Machine\States\MachineStateChange;
use Laraplate\MES\Machine\States\MachineStateIntervals;
use Laraplate\MES\Models\MachineStateInterval;

/**
 * Keeps the state history and the downtimes derived from it. Runs inside the processing job, on the
 * samples of one message in time order; it writes only what is new, so running it again changes nothing.
 * The intervals of one message are written in one transaction; the downtimes are settled after it.
 */
final class MachineStateRecorder
{
    public function __construct(
        private readonly MachineStateIntervals $intervals,
        private readonly MachineDowntimeDeriver $deriver,
    ) {}

    public function handle(MachineStateObserved $event): void
    {
        if ($event->samples === []) {
            return;
        }

        // One transaction for the batch: each state still locks the device, the lock is held until the batch is stored.
        $recorded = $event->samples[0]->device->getConnection()->transaction(function () use ($event): array {
            $change = new MachineStateChange();
            $tagged = [];

            foreach ($event->samples as $sample) {
                if ($sample->state !== null) {
                    $change = $change->merge($this->intervals->observe($sample->device, $sample->state, $sample->sample->ts));
                }
            }

            // Alarms after every state of the message, so one that shares the timestamp of a state change lands in the new interval.
            foreach ($event->samples as $sample) {
                if ($sample->alarm_code !== null) {
                    $interval = $this->intervals->tagAlarm($sample->device, $sample->alarm_code, $sample->sample->ts);

                    if ($interval instanceof MachineStateInterval) {
                        $tagged[] = $interval;
                    }
                }
            }

            return [$change, $tagged];
        });

        $this->settle($recorded[0], $recorded[1], $event->work_center_id);
    }

    /**
     * Brings the downtimes in line with what recording changed: merged-away intervals lose theirs, the others are synced.
     *
     * @param  list<MachineStateInterval>  $tagged  intervals that only got an alarm code
     */
    public function settle(MachineStateChange $change, array $tagged, int $work_center_id): void
    {
        foreach ($change->removed_starts as $removed => $kept) {
            $this->deriver->forget($work_center_id, $removed, $kept);
        }

        $ids = [];

        foreach ([...$change->changed, ...$tagged] as $interval) {
            $ids[$interval->id] = true;
        }

        foreach (array_keys($ids) as $id) {
            // Reloaded: a later sample of the same event may have changed or merged it since.
            $current = MachineStateInterval::query()->find($id);

            if ($current instanceof MachineStateInterval) {
                $this->deriver->sync($current);
            }
        }
    }
}
