<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Downtimes\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\Downtimes\DowntimeResource;
use Override;

final class CreateDowntime extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = DowntimeResource::class;
}
