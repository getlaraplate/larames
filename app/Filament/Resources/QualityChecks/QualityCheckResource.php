<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityChecks;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\QualityChecks\Pages\CreateQualityCheck;
use Laraplate\MES\Filament\Resources\QualityChecks\Pages\EditQualityCheck;
use Laraplate\MES\Filament\Resources\QualityChecks\Pages\ListQualityChecks;
use Laraplate\MES\Filament\Resources\QualityChecks\Schemas\QualityCheckForm;
use Laraplate\MES\Filament\Resources\QualityChecks\Tables\QualityChecksTable;
use Laraplate\MES\Models\QualityCheck;
use Override;
use UnitEnum;

final class QualityCheckResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = QualityCheck::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 50;

    #[Override]
    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/quality-checks';
    }

    public static function form(Schema $schema): Schema
    {
        return QualityCheckForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return QualityChecksTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQualityChecks::route('/'),
            'create' => CreateQualityCheck::route('/create'),
            'edit' => EditQualityCheck::route('/{record}/edit'),
        ];
    }
}
