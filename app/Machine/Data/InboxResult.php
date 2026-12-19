<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine\Data;

use Laraplate\MES\Models\MachineMessage;

final readonly class InboxResult
{
    public function __construct(
        public bool $duplicate,
        public MachineMessage $message,
    ) {}
}
