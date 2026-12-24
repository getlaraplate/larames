<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\WorkCenters\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\WorkCenters\WorkCenterResource;
use Override;

final class CreateWorkCenter extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = WorkCenterResource::class;
}
