<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laraplate\MES\Enums\MachineIncidentType;
use Laraplate\MES\Enums\MachineState;
use Laraplate\MES\Enums\SampleQuality;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Events\MachineStateObserved;
use Laraplate\MES\Events\PartsCounted;
use Laraplate\MES\Events\ProbeMeasured;
use Laraplate\MES\Events\ProcessValuesSampled;
use Laraplate\MES\Machine\Data\DeviceNotice;
use Laraplate\MES\Machine\Data\NormalizedLoss;
use Laraplate\MES\Machine\Data\NormalizedMessage;
use Laraplate\MES\Machine\Data\NormalizedSample;
use Laraplate\MES\Machine\Data\ResolvedSample;
use Laraplate\MES\Machine\Data\ResolvedSignal;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineIncident;
use Laraplate\MES\Models\MachineSource;

/**
 * The pipeline of one normalised message: resolve every sample to its signal, record what is not
 * configured, attribute, and dispatch the typed events grouped by device and role.
 *
 * The loss markers the agent sends (`losses[]`) become `data_dropped` incidents, once each: a second run of
 * the same message (reprocessing, a retry after a late failure) finds the incidents of the first.
 *
 * Resolve an instance per message (the container does): the resolver and the attributor keep what they
 * read for the duration of the message.
 */
final class MachineMessageProcessor
{
    public function __construct(
        private readonly SignalResolver $resolver,
        private readonly OperationAttributor $attributor,
        private readonly UnmappedSignalRecorder $unmapped,
        private readonly MachineIncidentRecorder $incidents,
    ) {}

    /**
     * @param  bool  $count_unmapped  false when the message is reprocessed, so counters do not grow
     */
    public function process(MachineSource $source, NormalizedMessage $message, CarbonInterface $received_at, bool $count_unmapped): void
    {
        $unmapped = [];
        $resolved = [];

        foreach ($message->samples as $sample) {
            $target = $this->resolver->resolve($source, $sample->device, $sample->signal);

            if (! $target instanceof ResolvedSignal) {
                $unmapped[] = $this->entry($sample->device, $sample->signal, $sample->value, $sample->ts);

                continue;
            }

            $resolved[] = [$target, $sample];
        }

        usort($resolved, static fn (array $a, array $b): int => $a[1]->ts <=> $b[1]->ts);
        $touched = [];
        $groups = [];
        $references = $this->references($resolved);
        $this->prepareAttribution($source, $resolved);

        foreach ($resolved as [$target, $sample]) {
            $touched[$target->device->id] = $target->device->id;

            if ($sample->quality === SampleQuality::Bad || $target->signal->role->isReference()) {
                continue;
            }

            $state = null;
            $alarm_code = null;

            if ($target->signal->role === SignalRole::State) {
                $state = $this->state($target, $sample);

                if (! $state instanceof MachineState) {
                    $unmapped[] = $this->entry($sample->device, mb_substr("{$sample->signal}#" . $this->text($sample->value), 0, 160), $sample->value, $sample->ts);

                    continue;
                }
            } elseif ($target->signal->role === SignalRole::Alarm) {
                $alarm_code = $this->text($sample->value);
            }

            [$order_reference, $operation_reference] = $this->referenceAt($references[$target->device->id] ?? [], $sample->ts);
            $attribution = $this->attributor->attribute($target, $sample, $order_reference, $operation_reference);
            $groups[$target->device->id][$this->eventFor($target->signal->role)][] = new ResolvedSample($target->device, $target->signal, $sample, $attribution->production_order_operation_id, $state, $alarm_code);
        }

        foreach ($message->notices as $notice) {
            $device = $this->resolver->device($source, $notice->device);

            if ($device instanceof MachineDevice) {
                $touched[$device->id] = $device->id;
            }

            if ($notice->type === DeviceNotice::BIRTH) {
                foreach ($notice->signals as $announced) {
                    if (! $this->resolver->resolve($source, $notice->device, $announced['signal']) instanceof ResolvedSignal) {
                        $unmapped[] = $this->entry($notice->device, $announced['signal'], null, $notice->ts);
                    }
                }
            } elseif ($device instanceof MachineDevice) {
                $offline = $this->offline($device, $notice);

                if ($offline instanceof ResolvedSample) {
                    $groups[$device->id][MachineStateObserved::class][] = $offline;
                }
            }
        }

        $this->recordLosses($source, $message->losses);
        $this->unmapped->recordMany($source, $unmapped, $count_unmapped);
        $this->touch($source, $touched, $received_at);
        $this->dispatch($groups);
    }

    /**
     * Opens one `data_dropped` incident per marker that has none yet, dated at the end of the lost range.
     * A marker matches an incident when its priority, range, count and reason do, whichever message reported it
     * (the message is kept in the detail of the first); a message that holds two identical markers still gets
     * two incidents, one each, on any number of runs.
     *
     * @param  list<NormalizedLoss>  $losses
     */
    private function recordLosses(MachineSource $source, array $losses): void
    {
        if ($losses === []) {
            return;
        }

        $wanted = [];

        foreach ($losses as $loss) {
            $detail = $this->lossDetail($loss);
            $wanted[$this->lossKey($detail)][] = [$loss, $detail];
        }

        $zone = now()->getTimezone();
        $from = min(array_map(static fn (NormalizedLoss $loss): CarbonImmutable => $loss->to_ts, $losses))->setTimezone($zone)->subSecond();
        $to = max(array_map(static fn (NormalizedLoss $loss): CarbonImmutable => $loss->to_ts, $losses))->setTimezone($zone)->addSecond();
        $recorded = [];

        // `occurred_at` is stored in the application time zone and keeps whole seconds: the range is widened by one second and the exact match is made on the detail.
        $existing = MachineIncident::query()
            ->withoutGlobalScopes()
            ->where('source_id', $source->id)
            ->where('type', MachineIncidentType::DataDropped->value)
            ->whereBetween('occurred_at', [$from, $to])
            ->get();

        foreach ($existing as $incident) {
            $key = $this->lossKey($incident->detail);
            $recorded[$key] = ($recorded[$key] ?? 0) + 1;
        }

        foreach ($wanted as $key => $entries) {
            foreach (array_slice($entries, $recorded[$key] ?? 0) as [$loss, $detail]) {
                $this->incidents->record($source, MachineIncidentType::DataDropped, $detail, null, $loss->to_ts->setTimezone($zone));
            }
        }
    }

    /**
     * @return array{message_id: string, priority: string, from_ts: string, to_ts: string, samples: int, reason: string}
     */
    private function lossDetail(NormalizedLoss $loss): array
    {
        return [
            'message_id' => $loss->message_id,
            'priority' => $loss->priority,
            'from_ts' => $loss->from_ts->toIso8601ZuluString('millisecond'),
            'to_ts' => $loss->to_ts->toIso8601ZuluString('millisecond'),
            'samples' => $loss->samples,
            'reason' => $loss->reason,
        ];
    }

    /**
     * The identity of a marker, built by position so the key order of the stored JSON does not matter. It leaves out
     * the message: an agent that crashes between sealing a batch and acknowledging its markers sends them again in a
     * later message, and that is the same loss, not a second one.
     *
     * @param  array<string, mixed>  $detail
     */
    private function lossKey(array $detail): string
    {
        return json_encode(array_map(static fn (string $field): mixed => $detail[$field] ?? null, ['priority', 'from_ts', 'to_ts', 'samples', 'reason']), JSON_THROW_ON_ERROR);
    }

    /**
     * The reference values of each device in the message, with the time each came into force.
     *
     * @param  list<array{ResolvedSignal, NormalizedSample}>  $resolved  in time order
     * @return array<int, list<array{ts: CarbonImmutable, kind: string, value: string}>>
     */
    private function references(array $resolved): array
    {
        $references = [];

        foreach ($resolved as [$target, $sample]) {
            if ($sample->quality === SampleQuality::Bad) {
                continue;
            }

            if ($target->signal->role === SignalRole::OrderReference) {
                $references[$target->device->id][] = ['ts' => $sample->ts, 'kind' => 'order', 'value' => $this->text($sample->value)];
            } elseif ($target->signal->role === SignalRole::OperationReference) {
                $references[$target->device->id][] = ['ts' => $sample->ts, 'kind' => 'operation', 'value' => $this->text($sample->value)];
            }
        }

        return $references;
    }

    /**
     * The order and operation references in force at a sample time: the latest reference sample not
     * after it. A sample older than every reference of its device has none.
     *
     * @param  list<array{ts: CarbonImmutable, kind: string, value: string}>  $references  in time order
     * @return array{0: ?string, 1: ?string}
     */
    private function referenceAt(array $references, CarbonImmutable $ts): array
    {
        $order = null;
        $operation = null;

        foreach ($references as $reference) {
            if ($reference['ts'] > $ts) {
                break;
            }

            if ($reference['kind'] === 'order') {
                $order = $reference['value'];
            } else {
                $operation = $reference['value'];
            }
        }

        return [$order, $operation];
    }

    /**
     * @param  list<array{ResolvedSignal, NormalizedSample}>  $resolved
     */
    private function prepareAttribution(MachineSource $source, array $resolved): void
    {
        if ($resolved === []) {
            return;
        }

        $work_centers = array_values(array_unique(array_map(static fn (array $pair): int => $pair[0]->work_center_id, $resolved)));
        $first = $resolved[0][1]->ts;
        $last = $resolved[array_key_last($resolved)][1]->ts;

        $this->attributor->prepare((int) $source->company_id, $work_centers, $first, $last);
    }

    private function state(ResolvedSignal $target, NormalizedSample $sample): ?MachineState
    {
        $map = $target->signal->config['map'] ?? [];
        $mapped = is_array($map) ? ($map[$this->text($sample->value)] ?? null) : null;

        return is_string($mapped) ? MachineState::tryFrom($mapped) : null;
    }

    private function offline(MachineDevice $device, DeviceNotice $notice): ?ResolvedSample
    {
        $signal = $device->signals->firstWhere('role', SignalRole::State);

        if ($signal === null) {
            return null;
        }

        $sample = new NormalizedSample($notice->device, $signal->key, $notice->ts, MachineState::Offline->value);

        return new ResolvedSample($device, $signal, $sample, null, MachineState::Offline);
    }

    /**
     * @return class-string
     */
    private function eventFor(SignalRole $role): string
    {
        return match ($role) {
            SignalRole::State, SignalRole::Alarm => MachineStateObserved::class,
            SignalRole::GoodCount, SignalRole::ScrapCount, SignalRole::TotalCount => PartsCounted::class,
            SignalRole::Measurement => ProbeMeasured::class,
            default => ProcessValuesSampled::class,
        };
    }

    /**
     * @param  array<int, array<class-string, list<ResolvedSample>>>  $groups
     */
    private function dispatch(array $groups): void
    {
        foreach ($groups as $by_event) {
            foreach ([MachineStateObserved::class, PartsCounted::class, ProbeMeasured::class, ProcessValuesSampled::class] as $event) {
                $samples = $by_event[$event] ?? [];

                if ($samples === []) {
                    continue;
                }

                usort($samples, static fn (ResolvedSample $a, ResolvedSample $b): int => $a->sample->ts <=> $b->sample->ts);
                $device = $samples[0]->device;
                $event::dispatch((int) $device->company_id, $device->id, (int) $device->work_center_id, $samples);
            }
        }
    }

    /**
     * Moves `last_seen_at` of the source and of the devices forward, never back.
     *
     * @param  array<int, int>  $device_ids
     */
    private function touch(MachineSource $source, array $device_ids, CarbonInterface $at): void
    {
        $forward = static fn (QueryBuilder $query): QueryBuilder => $query->where(static fn (QueryBuilder $inner): QueryBuilder => $inner->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $at));

        $forward(MachineSource::query()->withoutGlobalScopes()->toBase()->where('id', $source->id))->update(['last_seen_at' => $at]);

        if ($device_ids !== []) {
            $forward(MachineDevice::query()->withoutGlobalScopes()->toBase()->whereIn('id', array_values($device_ids)))->update(['last_seen_at' => $at]);
        }
    }

    /**
     * @return array{device: string, key: string, value: ?string, ts: CarbonImmutable}
     */
    private function entry(string $device, string $key, int|float|bool|string|null $value, CarbonImmutable $ts): array
    {
        return ['device' => $device, 'key' => $key, 'value' => $value === null ? null : $this->text($value), 'ts' => $ts];
    }

    private function text(int|float|bool|string $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }
}
