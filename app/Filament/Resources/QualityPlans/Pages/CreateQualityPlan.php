<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityPlans\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\QualityPlans\QualityPlanResource;
use Override;

final class CreateQualityPlan extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = QualityPlanResource::class;
}
