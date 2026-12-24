<?php

declare(strict_types=1);

namespace Laraplate\MES\Machine\Counts;

/**
 * The count rows of one signal in time order, by moment (`Y-m-d H:i:s.v` in the application timezone, which sorts
 * as text), so a batch finds the row before and after each sample without asking the database.
 */
final class CountTimeline
{
    /**
     * @var list<string>
     */
    private array $moments = [];

    /**
     * @var array<string, CountPoint>
     */
    private array $points = [];

    public function has(string $moment): bool
    {
        return isset($this->points[$moment]);
    }

    public function put(string $moment, CountPoint $point): void
    {
        if (! $this->has($moment)) {
            array_splice($this->moments, $this->firstAfter($moment), 0, [$moment]);
        }

        $this->points[$moment] = $point;
    }

    /**
     * The last row before the moment.
     */
    public function before(string $moment): ?CountPoint
    {
        $position = $this->firstNotBefore($moment) - 1;

        return $position < 0 ? null : $this->points[$this->moments[$position]];
    }

    /**
     * The first row after the moment.
     */
    public function after(string $moment): ?CountPoint
    {
        $position = $this->firstAfter($moment);

        return $position >= count($this->moments) ? null : $this->points[$this->moments[$position]];
    }

    /**
     * The position of the first moment at or after `$moment`.
     */
    private function firstNotBefore(string $moment): int
    {
        $low = 0;
        $high = count($this->moments);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if (strcmp($this->moments[$middle], $moment) < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The position of the first moment after `$moment`.
     */
    private function firstAfter(string $moment): int
    {
        $position = $this->firstNotBefore($moment);

        return $position < count($this->moments) && $this->moments[$position] === $moment ? $position + 1 : $position;
    }
}
