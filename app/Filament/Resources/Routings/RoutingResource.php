<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Routings;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\Routings\Pages\CreateRouting;
use Laraplate\MES\Filament\Resources\Routings\Pages\EditRouting;
use Laraplate\MES\Filament\Resources\Routings\Pages\ListRoutings;
use Laraplate\MES\Filament\Resources\Routings\Schemas\RoutingForm;
use Laraplate\MES\Filament\Resources\Routings\Tables\RoutingsTable;
use Laraplate\MES\Models\Routing;
use Override;
use UnitEnum;

final class RoutingResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Routing::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 30;

    #[Override]
    protected static ?string $recordTitleAttribute = 'version';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/routings';
    }

    public static function form(Schema $schema): Schema
    {
        return RoutingForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RoutingsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoutings::route('/'),
            'create' => CreateRouting::route('/create'),
            'edit' => EditRouting::route('/{record}/edit'),
        ];
    }
}
