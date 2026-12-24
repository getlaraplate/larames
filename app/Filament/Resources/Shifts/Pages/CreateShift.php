<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Shifts\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\Shifts\ShiftResource;
use Override;

final class CreateShift extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ShiftResource::class;
}
