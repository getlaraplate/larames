<?php

declare(strict_types=1);

namespace Laraplate\MES\Services;

use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Laraplate\MES\Enums\DowntimeCause;
use Laraplate\MES\Enums\DowntimeSource;
use Laraplate\MES\Events\DowntimeClosed;
use Laraplate\MES\Events\DowntimeOpened;
use Laraplate\MES\Machine\MachineConnectivity;
use Laraplate\MES\Machine\States\MachineTime;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\WorkCenter;

/**
 * Opens and closes work-center downtimes, computing their duration on close and
 * exposing whether a work center is currently down and how long it was down in a window.
 */
final class DowntimeService
{
    /**
     * Open a downtime on a work center. A work center has at most one open downtime.
     *
     * @throws DomainException when the work center already has an open downtime.
     */
    public function open(WorkCenter $work_center, DowntimeCause $cause, ?int $operation_id = null, ?string $notes = null): Downtime
    {
        throw_if(
            resolve(MachineConnectivity::class)->isConnected($work_center->id),
            new DomainException("Work center {$work_center->id} is connected to a machine: its downtimes come from the machine."),
        );

        throw_if(
            $this->isWorkCenterDown($work_center->id),
            new DomainException("Work center {$work_center->id} already has an open downtime."),
        );

        $downtime = Downtime::query()->create([
            'company_id' => $work_center->company_id,
            'work_center_id' => $work_center->id,
            'production_order_operation_id' => $operation_id,
            'cause' => $cause->value,
            'started_at' => now(),
            'ended_at' => null,
            'notes' => $notes,
        ]);

        DowntimeOpened::dispatch($downtime->company_id, $downtime->work_center_id, $downtime->id, $cause->value);

        return $downtime;
    }

    /**
     * Open the downtime of a machine stop (the dedicated action of the machine path): `machine` source,
     * the device and the alarm code, starting when the machine stopped. Opening the same stop again returns
     * the downtime it already has. A work center has at most one state device, so a start is unique per work center.
     */
    public function openFromMachine(MachineDevice $device, DowntimeCause $cause, CarbonInterface $started_at, ?string $alarm_code = null): Downtime
    {
        $existing = Downtime::query()
            ->where('work_center_id', $device->work_center_id)
            ->where('started_at', MachineTime::db($started_at))
            ->first();

        if ($existing instanceof Downtime) {
            return $existing;
        }

        $downtime = Downtime::writingAsMachine(static fn (): Downtime => Downtime::query()->create([
            'company_id' => $device->company_id,
            'work_center_id' => $device->work_center_id,
            'cause' => $cause->value,
            'started_at' => MachineTime::local($started_at),
            'ended_at' => null,
            'source' => DowntimeSource::Machine->value,
            'machine_device_id' => $device->id,
            'alarm_code' => $alarm_code,
        ]));

        DowntimeOpened::dispatch($downtime->company_id, $downtime->work_center_id, $downtime->id, $cause->value);

        return $downtime;
    }

    /**
     * Set the end of a machine downtime and its duration. `DowntimeClosed` is announced the first time
     * only; a later call that moves the end (a late sample split the stop) just rewrites the times.
     */
    public function closeFromMachine(Downtime $downtime, CarbonInterface $ended_at): Downtime
    {
        $current_end = $downtime->ended_at;
        $was_open = $current_end === null;

        if ($current_end !== null && $current_end->format('Y-m-d H:i:s.v') === MachineTime::db($ended_at)) {
            return $downtime;
        }

        $minutes = round($downtime->started_at->diffInMilliseconds($ended_at, true) / 60000, 4);

        Downtime::writingAsMachine(static fn () => $downtime->update(['ended_at' => MachineTime::local($ended_at), 'duration_minutes' => $minutes]));
        $downtime->refresh();

        if ($was_open) {
            DowntimeClosed::dispatch($downtime->company_id, $downtime->work_center_id, $downtime->id, (float) $downtime->duration_minutes);
        }

        return $downtime;
    }

    /**
     * Close an open downtime and persist its duration in minutes.
     *
     * @throws DomainException when the downtime is already closed.
     */
    public function close(Downtime $downtime): Downtime
    {
        throw_unless(
            $downtime->ended_at === null,
            new DomainException("Downtime {$downtime->id} is already closed."),
        );

        throw_if(
            $downtime->source === DowntimeSource::Machine,
            new DomainException("Downtime {$downtime->id} comes from a machine and ends when the machine leaves its state."),
        );

        $ended_at = now();

        $downtime->update([
            'ended_at' => $ended_at,
            'duration_minutes' => (float) $downtime->started_at->diffInMinutes($ended_at),
        ]);

        $downtime->refresh();

        DowntimeClosed::dispatch($downtime->company_id, $downtime->work_center_id, $downtime->id, (float) $downtime->duration_minutes);

        return $downtime;
    }

    /**
     * Whether the work center currently has an open downtime.
     */
    public function isWorkCenterDown(int $work_center_id): bool
    {
        return Downtime::query()
            ->where('work_center_id', $work_center_id)
            ->whereNull('ended_at')
            ->exists();
    }

    /**
     * Minutes of unplanned downtime on a work center that overlap a window.
     *
     * Planned maintenance is left out, matching {@see OeeCalculatorService::availability()}.
     */
    public function unplannedMinutesWithin(int $work_center_id, DateTimeInterface $from, DateTimeInterface $to, ?Closure $measure = null): float
    {
        return $this->downtimeMinutesWithin($work_center_id, $from, $to, false, $measure);
    }

    /**
     * Minutes of planned maintenance on a work center that overlap a window.
     */
    public function plannedMaintenanceMinutesWithin(int $work_center_id, DateTimeInterface $from, DateTimeInterface $to, ?Closure $measure = null): float
    {
        return $this->downtimeMinutesWithin($work_center_id, $from, $to, true, $measure, DowntimeCause::PlannedMaintenance);
    }

    /**
     * Minutes a work center was out of service within a window, planned maintenance included.
     */
    public function outOfServiceMinutesWithin(int $work_center_id, DateTimeInterface $from, DateTimeInterface $to): float
    {
        return $this->downtimeMinutesWithin($work_center_id, $from, $to, true);
    }

    /**
     * Each downtime is clipped to the window; an open one runs until now. `$measure` turns a clipped stretch
     * into minutes (the default is the elapsed time; availability passes the working time inside it).
     * With `$only` set, only downtimes of that cause count.
     *
     * @param  (Closure(CarbonInterface, CarbonInterface): float)|null  $measure
     */
    private function downtimeMinutesWithin(int $work_center_id, DateTimeInterface $from, DateTimeInterface $to, bool $include_planned, ?Closure $measure = null, ?DowntimeCause $only = null): float
    {
        $window_start = Carbon::parse($from);
        $window_end = Carbon::parse($to);

        return Downtime::query()
            ->where('work_center_id', $work_center_id)
            ->when($only, static fn (Builder $query, DowntimeCause $cause): Builder => $query->where('cause', $cause->value))
            ->when(! $include_planned, static fn (Builder $query): Builder => $query->where('cause', '!=', DowntimeCause::PlannedMaintenance->value))
            ->where('started_at', '<', $window_end)
            ->where(static fn (Builder $query): Builder => $query->whereNull('ended_at')->orWhere('ended_at', '>', $window_start))
            ->get()
            ->sum(static function (Downtime $downtime) use ($window_start, $window_end, $measure): float {
                $start = $downtime->started_at->max($window_start);
                $end = ($downtime->ended_at ?? now())->min($window_end);

                if (! $end->greaterThan($start)) {
                    return 0.0;
                }

                return $measure instanceof Closure ? $measure($start, $end) : (float) $start->diffInMinutes($end);
            });
    }
}
