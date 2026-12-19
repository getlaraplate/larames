<?php

declare(strict_types=1);

namespace Laraplate\MES\Services\DomainActions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\DomainActionRegistry;
use Laraplate\MES\Enums\DowntimeCause;
use Laraplate\MES\Enums\NonConformanceDisposition;
use Laraplate\MES\Machine\MachineMessageReprocessor;
use Laraplate\MES\Machine\MachineProfileService;
use Laraplate\MES\Models\Bom;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\LotNumber;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineProfile;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Services\BomExplosionService;
use Laraplate\MES\Services\DowntimeService;
use Laraplate\MES\Services\LotTracingService;
use Laraplate\MES\Services\MaterialConsumptionService;
use Laraplate\MES\Services\NonConformanceService;
use Laraplate\MES\Services\ProductionOrderOperationService;
use Laraplate\MES\Services\ProductionOrderService;
use Laraplate\MES\Services\QualityCheckService;

/**
 * Maps MES domain actions onto the services that implement them.
 *
 * Handlers stay thin: state guards and permissions live in
 * {@see \Laraplate\MES\Policies\MesModelPolicy} and the services, exactly as they
 * do for the Filament actions that drive the same code.
 */
final class MesDomainActionRegistrar
{
    public function register(DomainActionRegistry $registry): void
    {
        $registry->register(ProductionOrder::class, 'release', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderService::class)->release($record));
        $registry->register(ProductionOrder::class, 'complete', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderService::class)->complete($record, (float) ($payload['quantity_produced'] ?? 0), $payload['lot_code'] ?? null));
        $registry->register(ProductionOrder::class, 'cancel', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderService::class)->cancel($record));
        $registry->register(ProductionOrder::class, 'record_consumption', static fn (Model $record, array $payload, User $user): Model => resolve(MaterialConsumptionService::class)->recordManual(
            $record,
            (int) $payload['item_id'],
            (float) $payload['quantity'],
            (string) ($payload['uom'] ?? 'pcs'),
            isset($payload['production_order_operation_id']) ? (int) $payload['production_order_operation_id'] : null,
        ));

        $registry->register(ProductionOrderOperation::class, 'start', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderOperationService::class)->start($record));
        $registry->register(ProductionOrderOperation::class, 'complete', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderOperationService::class)->complete($record, isset($payload['actual_minutes']) ? (float) $payload['actual_minutes'] : null));
        $registry->register(ProductionOrderOperation::class, 'skip', static fn (Model $record, array $payload, User $user): Model => resolve(ProductionOrderOperationService::class)->skip($record));

        $registry->register(QualityCheck::class, 'execute', static fn (Model $record, array $payload, User $user): Model => resolve(QualityCheckService::class)->execute($record, $payload['measurements'] ?? []));

        $registry->register(NonConformance::class, 'resolve', static fn (Model $record, array $payload, User $user): Model => resolve(NonConformanceService::class)->resolve($record, NonConformanceDisposition::from((string) $payload['disposition'])));
        $registry->register(NonConformance::class, 'close', static fn (Model $record, array $payload, User $user): Model => resolve(NonConformanceService::class)->close($record));

        $registry->register(WorkCenter::class, 'open_downtime', static fn (Model $record, array $payload, User $user): Model => resolve(DowntimeService::class)->open(
            self::workCenter($record),
            DowntimeCause::from((string) $payload['cause']),
            isset($payload['production_order_operation_id']) ? (int) $payload['production_order_operation_id'] : null,
            $payload['notes'] ?? null,
        ));
        $registry->register(MachineMessage::class, 'reprocess', static fn (Model $record, array $payload, User $user): Model => resolve(MachineMessageReprocessor::class)->reprocess(self::machineMessage($record)));
        $registry->register(MachineDevice::class, 'apply_profile', static fn (Model $record, array $payload, User $user): Model => resolve(MachineProfileService::class)->apply(self::machineDevice($record), MachineProfile::query()->findOrFail((int) $payload['profile_id'])));
        $registry->register(MachineProfile::class, 'export', static fn (Model $record, array $payload, User $user): array => ['json' => resolve(MachineProfileService::class)->export(self::machineProfile($record))]);
        $registry->register(MachineSource::class, 'reprocess_range', static fn (Model $record, array $payload, User $user): array => ['reprocessed' => resolve(MachineMessageReprocessor::class)->reprocessRange(self::machineSource($record), Carbon::parse((string) $payload['from']), Carbon::parse((string) $payload['to']))]);
        $registry->register(Downtime::class, 'close', static fn (Model $record, array $payload, User $user): Model => resolve(DowntimeService::class)->close($record));

        $registry->register(Bom::class, 'explode', static fn (Model $record, array $payload, User $user): array => resolve(BomExplosionService::class)->explode(self::intValue($record->getAttribute('item_id'), 'item_id'), (float) ($payload['quantity'] ?? 1), Carbon::now()));

        $registry->register(LotNumber::class, 'forward_trace', static fn (Model $record, array $payload, User $user): array => resolve(LotTracingService::class)->forwardTrace(self::intValue($record->getKey(), 'key')));
        $registry->register(LotNumber::class, 'backward_trace', static fn (Model $record, array $payload, User $user): array => resolve(LotTracingService::class)->backwardTrace(self::intValue($record->getKey(), 'key')));
    }

    private static function machineDevice(Model $record): MachineDevice
    {
        if (! $record instanceof MachineDevice) {
            throw new InvalidArgumentException('Expected a machine device record.');
        }

        return $record;
    }

    private static function machineProfile(Model $record): MachineProfile
    {
        if (! $record instanceof MachineProfile) {
            throw new InvalidArgumentException('Expected a machine profile record.');
        }

        return $record;
    }

    private static function machineMessage(Model $record): MachineMessage
    {
        if (! $record instanceof MachineMessage) {
            throw new InvalidArgumentException('Expected a machine message record.');
        }

        return $record;
    }

    private static function machineSource(Model $record): MachineSource
    {
        if (! $record instanceof MachineSource) {
            throw new InvalidArgumentException('Expected a machine source record.');
        }

        return $record;
    }

    private static function workCenter(Model $record): WorkCenter
    {
        if (! $record instanceof WorkCenter) {
            throw new InvalidArgumentException('Expected a work center record.');
        }

        return $record;
    }

    /**
     * The registry hands every action a bare Model, so a key or a foreign key
     * reaches the service as mixed. A non-numeric value there means the record was
     * built wrong, which is worth saying rather than turning into 0 and querying
     * for a row that cannot exist.
     */
    private static function intValue(mixed $value, string $name): int
    {
        if (! is_numeric($value)) {
            throw new InvalidArgumentException(sprintf('Expected a numeric %s on the record.', $name));
        }

        return (int) $value;
    }
}
