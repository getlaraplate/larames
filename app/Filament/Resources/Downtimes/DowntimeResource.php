<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Downtimes;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\Downtimes\Pages\CreateDowntime;
use Laraplate\MES\Filament\Resources\Downtimes\Pages\EditDowntime;
use Laraplate\MES\Filament\Resources\Downtimes\Pages\ListDowntimes;
use Laraplate\MES\Filament\Resources\Downtimes\Schemas\DowntimeForm;
use Laraplate\MES\Filament\Resources\Downtimes\Tables\DowntimesTable;
use Laraplate\MES\Models\Downtime;
use Override;
use UnitEnum;

final class DowntimeResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Downtime::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 60;

    #[Override]
    protected static ?string $recordTitleAttribute = 'id';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/downtimes';
    }

    public static function form(Schema $schema): Schema
    {
        return DowntimeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DowntimesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDowntimes::route('/'),
            'create' => CreateDowntime::route('/create'),
            'edit' => EditDowntime::route('/{record}/edit'),
        ];
    }
}
