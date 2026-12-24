<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityChecks\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Resources\QualityChecks\QualityCheckResource;
use Override;

final class CreateQualityCheck extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = QualityCheckResource::class;
}
