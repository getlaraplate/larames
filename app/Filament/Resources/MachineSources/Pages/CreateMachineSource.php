<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineSources\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\MachineSources\MachineSourceResource;
use Override;

final class CreateMachineSource extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = MachineSourceResource::class;
}
