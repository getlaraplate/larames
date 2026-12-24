<?php

declare(strict_types=1);

namespace Laraplate\MES\Authorization;

use Laraplate\Core\Authorization\Contracts\DeclaresPermissions;
use Laraplate\MES\Models\Bom;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\LotNumber;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineProfile;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\WorkCenter;
use Override;

/**
 * MES domain permissions, checked by {@see \Laraplate\MES\Policies\MesModelPolicy}.
 */
final class MESPermissions implements DeclaresPermissions
{
    #[Override]
    public static function operations(): array
    {
        return [
            Bom::class => ['explode'],
            Downtime::class => ['close'],
            LotNumber::class => ['forward_trace', 'backward_trace'],
            MachineDevice::class => ['apply_profile'],
            MachineMessage::class => ['reprocess'],
            MachineProfile::class => ['export'],
            MachineSource::class => ['reprocess_range'],
            NonConformance::class => ['resolve', 'close'],
            ProductionOrder::class => ['release', 'complete', 'cancel', 'record_consumption'],
            ProductionOrderOperation::class => ['start', 'complete', 'skip'],
            QualityCheck::class => ['execute'],
            WorkCenter::class => ['open_downtime'],
        ];
    }

    #[Override]
    public static function excludedModels(): array
    {
        return [];
    }
}
