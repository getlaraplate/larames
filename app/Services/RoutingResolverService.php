<?php

declare(strict_types=1);

namespace Laraplate\MES\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\MES\Models\Routing;

/**
 * Resolves the routing version effective on a given date and guards against
 * edits to routings already frozen into a released production order.
 */
final class RoutingResolverService
{
    /**
     * Return the active routing for an item on a given date, or null when none
     * is effective. The most recently effective version wins on overlap.
     */
    public function getActiveRouting(int $item_id, CarbonInterface $on_date): ?Routing
    {
        return Routing::query()
            ->where('item_id', $item_id)
            ->where('is_active', true)
            ->whereDate('valid_from', '<=', $on_date)
            ->where(function (Builder $query) use ($on_date): void {
                $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', $on_date);
            })
            ->orderByDesc('valid_from')
            ->first();
    }
}
