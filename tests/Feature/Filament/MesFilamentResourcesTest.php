<?php

declare(strict_types=1);

use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\MES\Filament\Resources\Boms\BomResource;
use Laraplate\MES\Filament\Resources\Downtimes\DowntimeResource;
use Laraplate\MES\Filament\Resources\NonConformances\NonConformanceResource;
use Laraplate\MES\Filament\Resources\ProductionOrders\ProductionOrderResource;
use Laraplate\MES\Filament\Resources\QualityChecks\QualityCheckResource;
use Laraplate\MES\Filament\Resources\QualityPlans\QualityPlanResource;
use Laraplate\MES\Filament\Resources\Routings\RoutingResource;
use Laraplate\MES\Filament\Resources\Shifts\ShiftResource;
use Laraplate\MES\Filament\Resources\WorkCenters\WorkCenterResource;
use Laraplate\MES\Models\Bom;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\QualityPlan;
use Laraplate\MES\Models\Routing;
use Laraplate\MES\Models\Shift;
use Laraplate\MES\Models\WorkCenter;

uses(RefreshDatabase::class);

/**
 * @return array<class-string, class-string>
 */
function mesResourceModels(): array
{
    return [
        WorkCenterResource::class => WorkCenter::class,
        BomResource::class => Bom::class,
        RoutingResource::class => Routing::class,
        ProductionOrderResource::class => ProductionOrder::class,
        QualityPlanResource::class => QualityPlan::class,
        QualityCheckResource::class => QualityCheck::class,
        NonConformanceResource::class => NonConformance::class,
        DowntimeResource::class => Downtime::class,
        ShiftResource::class => Shift::class,
    ];
}

it('binds each MES resource to its model and registers a list page', function (): void {
    foreach (mesResourceModels() as $resource => $model) {
        expect($resource::getModel())->toBe($model)
            ->and($resource::getPages())->toHaveKey('index');
    }
});

it('offers create only for directly-managed resources', function (): void {
    // Service-driven aggregates expose no bare create page.
    expect(ProductionOrderResource::getPages())->not->toHaveKey('create')
        ->and(NonConformanceResource::getPages())->not->toHaveKey('create')
        ->and(WorkCenterResource::getPages())->toHaveKey('create')
        ->and(ShiftResource::getPages())->toHaveKey('create');
});

it('configures every MES resource form and table without throwing', function (): void {
    $livewire = $this->createStub(HasTable::class);

    foreach (array_keys(mesResourceModels()) as $resource) {
        expect($resource::form(Schema::make()))->toBeInstanceOf(Schema::class);

        $table = Table::make($livewire);
        $table->query(fn () => $resource::getModel()::query());
        $resource::table($table);

        expect($table->getQuery())->not->toBeNull();
    }
});
