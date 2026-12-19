<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineProfiles\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\MachineProfiles\MachineProfileResource;
use Override;

final class CreateMachineProfile extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = MachineProfileResource::class;
}
