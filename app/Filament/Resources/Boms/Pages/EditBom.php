<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Boms\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\Boms\BomResource;
use Override;

final class EditBom extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = BomResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
