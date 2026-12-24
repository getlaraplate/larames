<?php

declare(strict_types=1);

namespace Laraplate\MES\Enums;

enum MachineIncidentType: string
{
    case SeqGap = 'seq_gap';
    case ClockSkew = 'clock_skew';
    case MessageFailed = 'message_failed';
    case AuthFailure = 'auth_failure';
    case BridgeDown = 'bridge_down';
    case DeviceSilent = 'device_silent';
    case DataDropped = 'data_dropped';
    case ConfigRejected = 'config_rejected';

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
