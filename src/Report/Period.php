<?php

namespace Carbon\Pay\Report;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A run of whole days in the site's time zone, ending today.
 */
final class Period
{
    /** Ranges offered on the reports page, in days. */
    public const RANGES = [7, 30, 90, 365];
    public const DEFAULT_RANGE = 30;

    /** @var DateTimeImmutable First second of the first day. */
    private $start;

    /** @var int */
    private $days;

    private function __construct(DateTimeImmutable $start, int $days)
    {
        $this->start = $start;
        $this->days = $days;
    }

    public static function lastDays(int $days, int $now, DateTimeZone $tz): self
    {
        $days = max(1, $days);
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);

        return new self($today->sub(new DateInterval('P' . ($days - 1) . 'D')), $days);
    }

    /**
     * A range from user input, limited to RANGES.
     *
     * @param mixed $value
     */
    public static function sanitizeRange($value): int
    {
        $days = (int) $value;

        return in_array($days, self::RANGES, true) ? $days : self::DEFAULT_RANGE;
    }

    /**
     * The same number of days immediately before this one.
     */
    public function previous(): self
    {
        return new self($this->start->sub(new DateInterval('P' . $this->days . 'D')), $this->days);
    }

    public function from(): int
    {
        return $this->start->getTimestamp();
    }

    /**
     * Last second of the last day.
     */
    public function to(): int
    {
        return $this->start->add(new DateInterval('P' . $this->days . 'D'))->getTimestamp() - 1;
    }

    public function days(): int
    {
        return $this->days;
    }

    public function contains(int $timestamp): bool
    {
        return $timestamp >= $this->from() && $timestamp <= $this->to();
    }

    /**
     * Y-m-d of every day, oldest first.
     *
     * @return string[]
     */
    public function dayKeys(): array
    {
        $keys = [];
        for ($i = 0; $i < $this->days; $i++) {
            $keys[] = $this->start->add(new DateInterval('P' . $i . 'D'))->format('Y-m-d');
        }

        return $keys;
    }

    public function dayKey(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->start->getTimezone())->format('Y-m-d');
    }

    public function hour(int $timestamp): int
    {
        return (int) (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->start->getTimezone())->format('G');
    }
}
