<?php

declare(strict_types=1);

namespace Laraplate\MES\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Laraplate\MES\Machine\States\MachineDowntimeDeriver;
use Laraplate\MES\Models\MachineStateInterval;
use Override;

/**
 * A stop that is still going on produces no new message, so nothing would open its downtime once it
 * outlasts the micro-stop threshold: this sweep does.
 */
final class MachineOpenStopsCommand extends Command
{
    #[Override]
    protected $signature = 'mes:machine-open-stops';

    #[Override]
    protected $description = 'Open the downtime of machine stops that outlasted the micro-stop threshold <fg=magenta>(✨ Laraplate\MES)</fg=magenta>';

    public function handle(MachineDowntimeDeriver $deriver): int
    {
        $synced = 0;

        MachineStateInterval::query()
            ->open()
            ->whereHas('device', static fn (Builder $devices): Builder => $devices->where('is_active', true)->whereHas('source', static fn (Builder $sources): Builder => $sources->where('is_active', true)))
            ->chunkById(200, function (Collection $intervals) use ($deriver, &$synced): void {
                foreach ($intervals as $interval) {
                    try {
                        if ($deriver->sync($interval) !== null) {
                            $synced++;
                        }
                    } catch (UniqueConstraintViolationException) {
                        // The processing job opened the same downtime a moment earlier: nothing left to do.
                    }
                }
            });

        $this->info("Open stops with a downtime: {$synced}.");

        return self::SUCCESS;
    }
}
