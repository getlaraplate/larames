<?php

declare(strict_types=1);

namespace Laraplate\MES\Listeners;

use Laraplate\MES\Events\ProductionOrderCancelled;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Services\ComponentReservationService;

/**
 * Frees the BOM component reservations held for a production order when the
 * order is cancelled, returning the quantity to availability.
 */
final readonly class ReleaseComponentsForProductionOrder
{
    public function __construct(private ComponentReservationService $reservations) {}

    public function handle(ProductionOrderCancelled $event): void
    {
        $order = ProductionOrder::query()->withoutGlobalScopes()->find($event->production_order_id);

        if ($order === null) {
            return;
        }

        $this->reservations->releaseForOrder($order);
    }
}
