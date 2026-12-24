<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine\Counts;

use Laraplate\MES\Models\MachineCount;

/**
 * One count row of a signal while a batch is worked out: a stored one (its model) or one the batch is about to insert
 * (its index among the new rows).
 */
final readonly class CountPoint
{
    public function __construct(
        public float $raw_value,
        public ?int $row = null,
        public ?MachineCount $model = null,
    ) {}
}
