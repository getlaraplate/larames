<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityPlans\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\QualityPlans\QualityPlanResource;
use Override;

final class EditQualityPlan extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = QualityPlanResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
