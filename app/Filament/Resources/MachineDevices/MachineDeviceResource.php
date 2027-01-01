<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineDevices;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\MachineDevices\Pages\CreateMachineDevice;
use Laraplate\MES\Filament\Resources\MachineDevices\Pages\EditMachineDevice;
use Laraplate\MES\Filament\Resources\MachineDevices\Pages\ListMachineDevices;
use Laraplate\MES\Filament\Resources\MachineDevices\RelationManagers\SignalsRelationManager;
use Laraplate\MES\Filament\Resources\MachineDevices\Schemas\MachineDeviceForm;
use Laraplate\MES\Filament\Resources\MachineDevices\Tables\MachineDevicesTable;
use Laraplate\MES\Models\MachineDevice;
use Override;
use UnitEnum;

final class MachineDeviceResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = MachineDevice::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.machine_connectivity';

    #[Override]
    protected static ?int $navigationSort = 20;

    #[Override]
    protected static ?string $recordTitleAttribute = 'external_id';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/machine-devices';
    }

    public static function form(Schema $schema): Schema
    {
        return MachineDeviceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MachineDevicesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [SignalsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMachineDevices::route('/'),
            'create' => CreateMachineDevice::route('/create'),
            'edit' => EditMachineDevice::route('/{record}/edit'),
        ];
    }
}
