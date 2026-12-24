<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\WorkCenters\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\WorkCenters\WorkCenterResource;
use Override;

final class EditWorkCenter extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = WorkCenterResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
