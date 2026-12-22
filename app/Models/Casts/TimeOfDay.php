<?php

declare(strict_types=1);

namespace Laraplate\MES\Models\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Override;

/**
 * A time of day, read and written as `HH:MM:SS` on every engine.
 *
 * A schema `time` column is a TIME on most engines but a DATE on Oracle (yajra), which refuses a bare `09:00`
 * (ORA-01843) and reads the value back with a date in front. On Oracle the time is written on a fixed day,
 * 1970-01-01, in the connection's date format, so the column still sorts by time. SQL Server reads a TIME with
 * fractional seconds; they are dropped.
 *
 * @implements CastsAttributes<string, DateTimeInterface|string>
 */
final class TimeOfDay implements CastsAttributes
{
    private const string ORACLE_DAY = '1970-01-01';

    private const string PATTERN = '/^(?:\d{4}-\d{2}-\d{2}[ T])?(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?$/';

    /**
     * The stored value as `HH:MM:SS`, or as stored when it is not a time.
     *
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s');
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException(sprintf('The %s column holds a %s, not a time of day.', $key, get_debug_type($value)));
        }

        return self::normalize(mb_trim($value)) ?? $value;
    }

    /**
     * The time for the column: `HH:MM:SS`, or that time on 1970-01-01 in the date format on Oracle.
     *
     * @param  DateTimeInterface|string|null  $value
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException when the value is not a time of day.
     */
    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            $time = $value->format('H:i:s');
        } else {
            $time = self::normalize(mb_trim($value));

            if ($time === null) {
                throw new InvalidArgumentException(sprintf('The %s value [%s] is not a time of day (HH:MM or HH:MM:SS).', $key, $value));
            }
        }

        if ($model->getConnection()->getDriverName() !== 'oracle') {
            return $time;
        }

        return CarbonImmutable::parse(self::ORACLE_DAY . ' ' . $time, 'UTC')->format($model->getDateFormat());
    }

    private static function normalize(string $value): ?string
    {
        if (preg_match(self::PATTERN, $value, $parts) !== 1) {
            return null;
        }

        $hour = (int) $parts[1];
        $minute = (int) $parts[2];
        $second = (int) ($parts[3] ?? 0);

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }
}
