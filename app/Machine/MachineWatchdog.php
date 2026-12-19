<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Laraplate\MES\Enums\MachineIncidentType;
use Laraplate\MES\Enums\MachineMessageStatus;
use Laraplate\MES\Enums\MachineState;
use Laraplate\MES\Enums\MachineTransport;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Jobs\ProcessMachineMessageJob;
use Laraplate\MES\Listeners\MachineStateRecorder;
use Laraplate\MES\Machine\Mqtt\MachineBridge;
use Laraplate\MES\Machine\States\MachineStateChange;
use Laraplate\MES\Machine\States\MachineStateIntervals;
use Laraplate\MES\Machine\States\MachineTime;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineIncident;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\MachineStateInterval;

/**
 * Notices what stopped sending. A device silent for longer than its source's `heartbeat_timeout_seconds`
 * opens one `device_silent` incident, which closes when it is heard again; a stopped MQTT bridge opens
 * `bridge_down` (see {@see self::checkBridge()}). It also queues again the messages left pending. The
 * synthetic `Offline` state interval belongs to the state step.
 */
final class MachineWatchdog
{
    private const int STALE_PENDING_MINUTES = 5;

    private const int BRIDGE_STALE_SECONDS = 60;

    private const int DEVICE_CHUNK = 200;

    public function __construct(
        private readonly MachineIncidentRecorder $incidents,
        private readonly MachineStateIntervals $intervals,
        private readonly MachineStateRecorder $states,
    ) {}

    /**
     * @return int how many incidents were opened
     */
    public function sweep(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $open = array_flip(MachineIncident::query()
            ->withoutGlobalScopes()
            ->unresolved()
            ->where('type', MachineIncidentType::DeviceSilent->value)
            ->pluck('device_id')
            ->all());
        $opened = 0;

        MachineDevice::query()
            ->where('is_active', true)
            ->whereHas('source', static fn (Builder $sources): Builder => $sources->where('is_active', true))
            ->with('source')
            ->chunkById(self::DEVICE_CHUNK, function (Collection $devices) use ($open, $now, &$opened): void {
                $ids = $devices->modelKeys();
                // One read each per chunk, whatever the number of devices: who has a state signal, who is Offline now.
                $with_state = array_flip(MachineSignal::query()->withoutGlobalScopes()->whereIn('device_id', $ids)->where('role', SignalRole::State->value)->distinct()->pluck('device_id')->all());
                $offline = MachineStateInterval::query()->open()->whereIn('device_id', $ids)->where('state', MachineState::Offline->value)->get()->keyBy('device_id');

                foreach ($devices as $device) {
                    $opened += $this->check($device, $now, isset($open[$device->id]), isset($with_state[$device->id]), $offline->get($device->id));
                }
            });

        $this->requeueStalePending($now);

        return $opened + $this->checkBridge($now);
    }

    /**
     * Touches the device only when its state changes: a silent device already Offline and a heard one with no open
     * Offline interval need no write.
     *
     * @return int 1 when a silent incident was opened, 0 otherwise
     */
    private function check(MachineDevice $device, CarbonImmutable $now, bool $has_incident, bool $has_state, ?MachineStateInterval $offline): int
    {
        $source = $device->source;

        if (! $source instanceof MachineSource) {
            return 0;
        }

        $seen = CarbonImmutable::instance($device->last_seen_at ?? $device->created_at);
        $silent_seconds = (int) $seen->diffInSeconds($now, true);
        $is_silent = $silent_seconds > $source->heartbeat_timeout_seconds;

        if ($is_silent && $has_state && ! $offline instanceof MachineStateInterval) {
            $this->markOffline($device, $seen);
        } elseif (! $is_silent && $offline instanceof MachineStateInterval) {
            $this->markOnline($device, $seen, $offline);
        }

        if ($is_silent && ! $has_incident) {
            $this->incidents->record($source, MachineIncidentType::DeviceSilent, [
                'device' => $device->external_id,
                'silent_seconds' => $silent_seconds,
            ], $device, $now);

            return 1;
        }

        if (! $is_silent && $has_incident) {
            $this->incidents->resolve($source, MachineIncidentType::DeviceSilent, $device);
        }

        return 0;
    }

    private function markOffline(MachineDevice $device, CarbonImmutable $seen): void
    {
        // A device clock ahead of the server leaves its last interval starting after `$seen`: Offline follows that interval.
        $latest = MachineStateInterval::query()->where('device_id', $device->id)->max('started_at');
        $at = is_string($latest) && CarbonImmutable::parse($latest, config()->string('app.timezone'))->greaterThanOrEqualTo($seen)
            ? CarbonImmutable::parse($latest, config()->string('app.timezone'))->addMillisecond()
            : $seen;

        $this->states->settle($this->intervals->observe($device, MachineState::Offline, $at), [], (int) $device->work_center_id);
    }

    private function markOnline(MachineDevice $device, CarbonImmutable $seen, MachineStateInterval $offline): void
    {
        if (! $seen->greaterThan($offline->started_at)) {
            return;
        }

        // Another writer may have closed the interval since it was read: only the one that closes it settles.
        $closed = MachineStateInterval::query()->whereKey($offline->id)->whereNull('ended_at')->update(['ended_at' => MachineTime::db($seen)]);

        if ($closed === 1) {
            $this->states->settle(new MachineStateChange([$offline->refresh()]), [], (int) $device->work_center_id);
        }
    }

    /**
     * The bridge writes a heartbeat every few seconds. A heartbeat older than a minute, or none, means
     * the bridge is down: one `bridge_down` incident per active mqtt source (incidents belong to a
     * source), closed when the heartbeat is fresh again. Nothing while no mqtt source is active.
     *
     * @return int how many incidents were opened
     */
    private function checkBridge(CarbonImmutable $now): int
    {
        $sources = MachineSource::query()->where('transport', MachineTransport::Mqtt->value)->where('is_active', true)->get();

        if ($sources->isEmpty()) {
            return 0;
        }

        $heartbeat = Cache::get(MachineBridge::HEARTBEAT_KEY);
        $age = is_numeric($heartbeat) ? max(0, $now->getTimestamp() - (int) $heartbeat) : null;
        $is_down = $age === null || $age > self::BRIDGE_STALE_SECONDS;
        $open = MachineIncident::query()
            ->withoutGlobalScopes()
            ->unresolved()
            ->where('type', MachineIncidentType::BridgeDown->value)
            ->pluck('source_id')
            ->all();
        $opened = 0;

        foreach ($sources as $source) {
            $has_incident = in_array($source->id, $open, true);

            if ($is_down && ! $has_incident) {
                $this->incidents->record($source, MachineIncidentType::BridgeDown, ['heartbeat_age_seconds' => $age], null, $now);
                $opened++;
            } elseif (! $is_down && $has_incident) {
                $this->incidents->resolve($source, MachineIncidentType::BridgeDown);
            }
        }

        return $opened;
    }

    /**
     * A message still pending a few minutes after it arrived lost its job (the queue was down when it
     * was stored, or the worker died): queue it again. Processing is idempotent, so a job that is in
     * fact still waiting does no harm.
     */
    private function requeueStalePending(CarbonImmutable $now): void
    {
        MachineMessage::query()
            ->withoutGlobalScopes()
            ->where('status', MachineMessageStatus::Pending->value)
            ->where('received_at', '<', $now->subMinutes(self::STALE_PENDING_MINUTES))
            ->select(['id', 'source_id'])
            ->each(static fn (MachineMessage $message) => ProcessMachineMessageJob::dispatch($message->id, $message->source_id));
    }
}
