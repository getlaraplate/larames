<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laraplate\MES\Contracts\StockMovementRecorder;
use Laraplate\MES\Contracts\StockReader;
use Laraplate\MES\Enums\ConsumptionMethod;
use Laraplate\MES\Events\MaterialShortageDetected;
use Laraplate\MES\Jobs\BackflushMaterialsJob;
use Laraplate\MES\Models\MaterialConsumption;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

function atomicBackflushOperation(): ProductionOrderOperation
{
    $company = MesTestHelpers::makeCompany();
    $finished = MesTestHelpers::makeItem($company->id);
    $component = MesTestHelpers::makeItem($company->id);
    $warehouse = MesTestHelpers::makeWarehouse($company->id);
    $work_center = WorkCenter::factory()->create(['company_id' => $company->id]);

    $order = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'item_id' => $finished->id,
        'warehouse_id' => $warehouse->id,
        'quantity_planned' => 10,
        'quantity_produced' => null,
        'bom_snapshot' => [
            'id' => 1,
            'version' => 'v1',
            'lines' => [[
                'item_id' => $component->id,
                'quantity' => 2.0,
                'uom' => 'pcs',
                'consumption_method' => ConsumptionMethod::Backflush->value,
                'routing_operation_id' => 50,
            ]],
        ],
    ]);

    return ProductionOrderOperation::factory()->create([
        'production_order_id' => $order->id,
        'work_center_id' => $work_center->id,
        'routing_operation_id' => 50,
        'sequence' => 10,
    ]);
}

function atomicBackflushReader(float $available): StockReader
{
    $reader = Mockery::mock(StockReader::class);
    $reader->shouldReceive('availableQuantity')->andReturn($available);

    return $reader;
}

it('leaves no consumption row when the stock movement fails', function (): void {
    $operation = atomicBackflushOperation();

    $recorder = Mockery::mock(StockMovementRecorder::class);
    $recorder->shouldReceive('record')->andThrow(new RuntimeException('stock exploded'));

    expect(static function () use ($operation, $recorder): void {
        (new BackflushMaterialsJob($operation->id))->handle($recorder, atomicBackflushReader(1_000_000.0));
    })
        ->toThrow(RuntimeException::class, 'stock exploded')
        ->and(MaterialConsumption::query()->count())->toBe(0);
});

it('records a short line as a stock shortage and dispatches the shortage event', function (): void {
    Event::fake([MaterialShortageDetected::class]);
    $operation = atomicBackflushOperation();

    $recorder = Mockery::mock(StockMovementRecorder::class);
    $recorder->shouldReceive('record');

    (new BackflushMaterialsJob($operation->id))->handle($recorder, atomicBackflushReader(5.0));

    Event::assertDispatched(MaterialShortageDetected::class);
    expect(MaterialConsumption::query()->where('stock_shortage', true)->count())->toBe(1);
});
