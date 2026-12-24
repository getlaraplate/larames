<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Routings\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\Routings\RoutingResource;
use Override;

final class CreateRouting extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = RoutingResource::class;
}
