<?php

declare(strict_types=1);

namespace Laraplate\MES\Enums;

enum MachineState: string
{
    case Running = 'running';
    case Idle = 'idle';
    case Setup = 'setup';
    case Stopped = 'stopped';
    case Fault = 'fault';
    case Maintenance = 'maintenance';
    case Offline = 'offline';

    /**
     * Returns an 'in:...' validation rule string for all enum values.
     */
    public static function validationRule(): string
    {
        return 'in:' . implode(',', array_column(self::cases(), 'value'));
    }

    /**
     * Returns all enum values as an array.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
