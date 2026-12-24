<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\NonConformances\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\NonConformances\NonConformanceResource;
use Override;

final class EditNonConformance extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = NonConformanceResource::class;
}
