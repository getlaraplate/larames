<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineIncidents;

use BackedEnum;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\MachineIncidents\Pages\ListMachineIncidents;
use Laraplate\MES\Filament\Resources\MachineIncidents\Tables\MachineIncidentsTable;
use Laraplate\MES\Models\MachineIncident;
use Override;
use UnitEnum;

/**
 * Read-only: these records are written by the machine pipeline, never by hand.
 */
final class MachineIncidentResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = MachineIncident::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.machine_connectivity';

    #[Override]
    protected static ?int $navigationSort = 60;

    #[Override]
    protected static ?string $recordTitleAttribute = 'type';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/machine-incidents';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return MachineIncidentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMachineIncidents::route('/'),
        ];
    }
}
