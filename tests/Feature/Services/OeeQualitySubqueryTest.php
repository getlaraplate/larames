<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\MES\Enums\QualityCheckStatus;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Services\OeeCalculatorService;

uses(RefreshDatabase::class);

/**
 * Inserts copies of a template row, one per number, in chunks that stay under every driver's parameter limit.
 *
 * @param  class-string<Illuminate\Database\Eloquent\Model>  $model
 * @param  list<array<string, mixed>>  $overrides
 * @return list<int>
 */
function oeeQualitySubqueryBulkCopyRows(string $model, object $template, array $overrides): array
{
    $base = (array) $template;
    unset($base['id'], $base['is_deleted']);

    foreach (array_chunk($overrides, 200) as $chunk) {
        $model::query()->withoutGlobalScopes()->toBase()->insert(
            array_map(static fn (array $override): array => [...$base, ...$override], $chunk),
        );
    }

    return $model::query()->withoutGlobalScopes()->toBase()->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
}

it('computes the order-based quality of a work center with 3000 historical operations without a large IN list', function (): void {
    $work_center = WorkCenter::factory()->create();
    $other_work_center = WorkCenter::factory()->create(['company_id' => $work_center->company_id]);
    $template_order = ProductionOrder::factory()->create(['company_id' => $work_center->company_id]);
    $template_operation = ProductionOrderOperation::factory()->create([
        'production_order_id' => $template_order->id,
        'work_center_id' => $work_center->id,
    ]);

    $order_overrides = [];

    for ($i = 1; $i <= 3000; $i++) {
        $order_overrides[] = ['number' => 'PO-H' . $i];
    }
    $order_ids = array_values(array_filter(
        oeeQualitySubqueryBulkCopyRows(ProductionOrder::class, ProductionOrder::query()->withoutGlobalScopes()->toBase()->find($template_order->id), $order_overrides),
        static fn (int $id): bool => $id !== $template_order->id,
    ));

    oeeQualitySubqueryBulkCopyRows(
        ProductionOrderOperation::class,
        ProductionOrderOperation::query()->withoutGlobalScopes()->toBase()->find($template_operation->id),
        array_map(static fn (int $order_id): array => ['production_order_id' => $order_id, 'work_center_id' => $work_center->id], $order_ids),
    );

    // An order that only the other work center touches: its checks must not count.
    $foreign_order = ProductionOrder::factory()->create(['company_id' => $work_center->company_id]);
    ProductionOrderOperation::factory()->create(['production_order_id' => $foreign_order->id, 'work_center_id' => $other_work_center->id]);

    $day = now()->startOfDay();
    $make_check = static function (int $order_id, QualityCheckStatus $status, $checked_at) use ($work_center, $template_order): void {
        QualityCheck::factory()->create([
            'company_id' => $work_center->company_id,
            'production_order_id' => $order_id,
            'item_id' => $template_order->item_id,
            'status' => $status->value,
            'checked_at' => $checked_at,
        ]);
    };

    foreach (array_slice($order_ids, 0, 30) as $order_id) {
        $make_check($order_id, QualityCheckStatus::Passed, $day->copy()->addHours(2));
    }

    foreach (array_slice($order_ids, 30, 10) as $order_id) {
        $make_check($order_id, QualityCheckStatus::Failed, $day->copy()->addHours(3));
    }
    $make_check($order_ids[50], QualityCheckStatus::Passed, $day->copy()->subDays(3));
    $make_check($foreign_order->id, QualityCheckStatus::Failed, $day->copy()->addHours(2));

    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = count($query->bindings);
    });

    $ratio = resolve(OeeCalculatorService::class)->quality($work_center->id, $day, $day->copy()->addHours(8));

    expect($ratio)->toBe(0.75)
        ->and(max($statements))->toBeLessThanOrEqual(50);
});
