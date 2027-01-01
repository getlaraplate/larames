<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityPlans;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\MES\Filament\Resources\QualityPlans\Pages\CreateQualityPlan;
use Laraplate\MES\Filament\Resources\QualityPlans\Pages\EditQualityPlan;
use Laraplate\MES\Filament\Resources\QualityPlans\Pages\ListQualityPlans;
use Laraplate\MES\Filament\Resources\QualityPlans\Schemas\QualityPlanForm;
use Laraplate\MES\Filament\Resources\QualityPlans\Tables\QualityPlansTable;
use Laraplate\MES\Models\QualityPlan;
use Override;
use UnitEnum;

final class QualityPlanResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = QualityPlan::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'mes.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 55;

    #[Override]
    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'mes/quality-plans';
    }

    public static function form(Schema $schema): Schema
    {
        return QualityPlanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return QualityPlansTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQualityPlans::route('/'),
            'create' => CreateQualityPlan::route('/create'),
            'edit' => EditQualityPlan::route('/{record}/edit'),
        ];
    }
}
