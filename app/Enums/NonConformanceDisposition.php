<?php

declare(strict_types=1);

namespace Laraplate\MES\Enums;

enum NonConformanceDisposition: string
{
    case Scrap = 'scrap';
    case Rework = 'rework';
    case UseAsIs = 'use_as_is';
    case ReturnToSupplier = 'return_to_supplier';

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
