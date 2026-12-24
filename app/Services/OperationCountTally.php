<?php

declare(strict_types=1);

namespace Laraplate\MES\Services;

use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\MES\Enums\ProductionOrderOperationStatus;
use Laraplate\MES\Events\OperationTargetReached;
use Laraplate\MES\Machine\Counts\CountTotals;
use Laraplate\MES\Models\MachineCount;
use Laraplate\MES\Models\ProductionOrderOperation;

/**
 * Keeps the machine quantities of an operation equal to the sum of its attributed count rows, so they can
 * be recomputed at any time. The first time the good pieces reach the order's planned quantity the
 * operation is stamped and {@see OperationTargetReached} is dispatched; a recount never clears the stamp.
 * Only an operation in progress is announced: late counts of a closed one still update its quantities.
 *
 * The recorder adds each batch to the quantities in SQL ({@see self::add()}); {@see self::refresh()} recounts them
 * from the rows, for what an addition cannot express and to repair them.
 */
final class OperationCountTally
{
    public function __construct(
        private readonly CacheLabelInvalidator $invalidator,
    ) {}

    /**
     * Recounts the machine quantities of the operation from its rows, then announces the target when it is reached.
     * The operation is locked while its rows are summed: a batch adding to it meanwhile waits, or is waited for and
     * counted, so a recount never overwrites an addition.
     */
    public function refresh(int $operation_id): void
    {
        $recounted = new ProductionOrderOperation()->getConnection()->transaction(function () use ($operation_id): ?array {
            $operation = ProductionOrderOperation::query()->with('productionOrder')->lockForUpdate()->find($operation_id);

            if (! $operation instanceof ProductionOrderOperation) {
                return null;
            }

            $good = 0.0;
            $scrap = 0.0;

            foreach ($this->sumsByDevice($operation_id) as $device) {
                $effective = CountTotals::effective($device['good'], $device['scrap'], $device['total']);
                $good += $effective['good'];
                $scrap += $device['scrap'];
            }

            $operation->forceFill(['machine_good_quantity' => $good, 'machine_scrap_quantity' => $scrap])->save();

            return ['operation' => $operation, 'good' => $good];
        });

        if ($recounted !== null) {
            $this->announceWhenReached($recounted['operation'], $recounted['good']);
        }
    }

    /**
     * Adds to the machine quantities, in SQL, what one batch of one device changed, so concurrent batches of other
     * devices add up. Call it in the transaction that writes the batch, before its rows are written: it reads what the
     * device had counted before. The good pieces of a device are the sum of its good counter once that is above
     * zero ({@see CountTotals}), so an addition is exact only then: an operation the device has not counted a good
     * piece for yet, or whose good pieces the batch lowers (a late sample), is left to {@see self::refresh()}.
     *
     * @param  array<int, array{good: float, scrap: float, total: float}>  $deltas  what the batch changed in the rows of each operation
     * @return array{added: list<int>, recount: list<int>} the operations added to (announce them after the commit) and
     *                                                     the ones to recount after the commit
     */
    public function add(int $device_id, array $deltas): array
    {
        $added = [];
        $recount = [];
        // Operations in key order: two batches adding to the same operations lock them in the same order.
        ksort($deltas);

        foreach ($deltas as $operation_id => $delta) {
            if ($delta['good'] === 0.0 && $delta['scrap'] === 0.0 && $delta['total'] === 0.0) {
                continue;
            }

            if ($delta['good'] < 0.0 || ! $this->hasCountedGood($operation_id, $device_id)) {
                $recount[] = $operation_id;

                continue;
            }

            // The good counter already counts: the total no longer decides the good pieces.
            if ($delta['good'] === 0.0 && $delta['scrap'] === 0.0) {
                continue;
            }

            $updated = ProductionOrderOperation::query()
                ->whereKey($operation_id)
                ->incrementEach(['machine_good_quantity' => $delta['good'], 'machine_scrap_quantity' => $delta['scrap']]);

            if ($updated === 0) {
                continue;
            }

            // The update fires no model event: the cached reads of the operation go as a save would make them go.
            $this->invalidator->flushRecord(new ProductionOrderOperation()->newFromBuilder(['id' => $operation_id]));
            $added[] = $operation_id;
        }

        return ['added' => $added, 'recount' => $recount];
    }

    /**
     * Announces the target of the operations {@see self::add()} added to, once their batch is committed.
     *
     * @param  list<int>  $operation_ids
     */
    public function announce(array $operation_ids): void
    {
        if ($operation_ids === []) {
            return;
        }

        $operations = ProductionOrderOperation::query()
            ->with('productionOrder')
            ->whereKey($operation_ids)
            ->whereNull('target_reached_at')
            ->where('status', ProductionOrderOperationStatus::InProgress->value)
            ->get();

        foreach ($operations as $operation) {
            $this->announceWhenReached($operation, (float) $operation->machine_good_quantity);
        }
    }

    private function announceWhenReached(ProductionOrderOperation $operation, float $good): void
    {
        $order = $operation->productionOrder;
        $planned = $order === null ? 0.0 : (float) $order->quantity_planned;

        if ($order === null || $planned <= 0.0 || $good < $planned || $operation->status !== ProductionOrderOperationStatus::InProgress) {
            return;
        }

        // The stamp and the announcement stand or fall together: a failed dispatch leaves no stamp, and a
        // concurrent refresh that lost the race stamps nothing and announces nothing.
        $operation->getConnection()->transaction(function () use ($operation, $order, $good, $planned): void {
            $stamped = ProductionOrderOperation::query()
                ->whereKey($operation->id)
                ->whereNull('target_reached_at')
                ->toBase()
                ->update(['target_reached_at' => now()->format('Y-m-d H:i:s')]);

            if ($stamped === 1) {
                OperationTargetReached::dispatch((int) $order->company_id, $operation->production_order_id, $operation->id, $operation->work_center_id, $good, $planned);
            }
        });
    }

    /**
     * Whether the device has counted a good piece for the operation: deltas are never negative, so one row above zero is enough.
     */
    private function hasCountedGood(int $operation_id, int $device_id): bool
    {
        return MachineCount::query()
            ->withoutGlobalScopes()
            ->where('production_order_operation_id', $operation_id)
            ->where('device_id', $device_id)
            ->where('good', '>', 0)
            ->exists();
    }

    /**
     * @return list<array{good: float, scrap: float, total: float}>
     */
    private function sumsByDevice(int $operation_id): array
    {
        $rows = MachineCount::query()
            ->withoutGlobalScopes()
            ->toBase()
            ->where('production_order_operation_id', $operation_id)
            ->groupBy('device_id')
            ->selectRaw('SUM(good) as good, SUM(scrap) as scrap, SUM(total) as total')
            ->get();
        $sums = [];

        foreach ($rows as $row) {
            $sums[] = [
                'good' => is_numeric($row->good) ? (float) $row->good : 0.0,
                'scrap' => is_numeric($row->scrap) ? (float) $row->scrap : 0.0,
                'total' => is_numeric($row->total) ? (float) $row->total : 0.0,
            ];
        }

        return $sums;
    }
}
