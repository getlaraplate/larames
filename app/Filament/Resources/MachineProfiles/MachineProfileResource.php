<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineProfiles;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\MachineProfiles\Pages\CreateMachineProfile;
use Laraplate\MES\Filament\Resources\MachineProfiles\Pages\EditMachineProfile;
use Laraplate\MES\Filament\Resources\MachineProfiles\Pages\ListMachineProfiles;
use Laraplate\MES\Filament\Resources\MachineProfiles\Schemas\MachineProfileForm;
use Laraplate\MES\Filament\Resources\MachineProfiles\Tables\MachineProfilesTable;
use Laraplate\MES\Models\MachineProfile;
use Override;
use UnitEnum;

final class MachineProfileResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = MachineProfile::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.machine_connectivity';

    #[Override]
    protected static ?int $navigationSort = 30;

    #[Override]
    protected static ?string $recordTitleAttribute = 'model';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/machine-profiles';
    }

    public static function form(Schema $schema): Schema
    {
        return MachineProfileForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MachineProfilesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMachineProfiles::route('/'),
            'create' => CreateMachineProfile::route('/create'),
            'edit' => EditMachineProfile::route('/{record}/edit'),
        ];
    }
}
