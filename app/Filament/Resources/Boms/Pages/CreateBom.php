<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Boms\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\Boms\BomResource;
use Override;

final class CreateBom extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = BomResource::class;
}
