<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineDevices\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\MachineDevices\MachineDeviceResource;
use Override;

final class CreateMachineDevice extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = MachineDeviceResource::class;
}
