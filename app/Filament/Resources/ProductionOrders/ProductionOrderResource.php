<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\ProductionOrders;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\ProductionOrders\Pages\EditProductionOrder;
use Laraplate\MES\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use Laraplate\MES\Filament\Resources\ProductionOrders\RelationManagers\LotNumbersRelationManager;
use Laraplate\MES\Filament\Resources\ProductionOrders\RelationManagers\MaterialConsumptionsRelationManager;
use Laraplate\MES\Filament\Resources\ProductionOrders\RelationManagers\OperationsRelationManager;
use Laraplate\MES\Filament\Resources\ProductionOrders\RelationManagers\QualityChecksRelationManager;
use Laraplate\MES\Filament\Resources\ProductionOrders\Schemas\ProductionOrderForm;
use Laraplate\MES\Filament\Resources\ProductionOrders\Tables\ProductionOrdersTable;
use Laraplate\MES\Models\ProductionOrder;
use Override;
use UnitEnum;

/**
 * Production orders are created and advanced through ProductionOrderService
 * (number allocation, immutable snapshots, state transitions), so this resource
 * intentionally offers list and edit only — creation goes through the service /
 * domain actions, not a bare Filament form. Its operations, consumptions,
 * quality checks and lots are shown read-only; state transitions are not offered here.
 */
final class ProductionOrderResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = ProductionOrder::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 40;

    #[Override]
    protected static ?string $recordTitleAttribute = 'number';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/production-orders';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return ProductionOrderForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductionOrdersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            OperationsRelationManager::class,
            MaterialConsumptionsRelationManager::class,
            QualityChecksRelationManager::class,
            LotNumbersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionOrders::route('/'),
            'edit' => EditProductionOrder::route('/{record}/edit'),
        ];
    }
}
