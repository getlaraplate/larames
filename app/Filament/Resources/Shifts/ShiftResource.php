<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Shifts;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\Shifts\Pages\CreateShift;
use Laraplate\MES\Filament\Resources\Shifts\Pages\EditShift;
use Laraplate\MES\Filament\Resources\Shifts\Pages\ListShifts;
use Laraplate\MES\Filament\Resources\Shifts\Schemas\ShiftForm;
use Laraplate\MES\Filament\Resources\Shifts\Tables\ShiftsTable;
use Laraplate\MES\Models\Shift;
use Override;
use UnitEnum;

final class ShiftResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Shift::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 70;

    #[Override]
    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/shifts';
    }

    public static function form(Schema $schema): Schema
    {
        return ShiftForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ShiftsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShifts::route('/'),
            'create' => CreateShift::route('/create'),
            'edit' => EditShift::route('/{record}/edit'),
        ];
    }
}
