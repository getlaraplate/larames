<?php

declare(strict_types=1);

namespace Laraplate\MES\Contracts;

use Laraplate\MES\Data\StockMovementData;

interface StockMovementRecorder
{
    public function record(StockMovementData $data): void;
}
