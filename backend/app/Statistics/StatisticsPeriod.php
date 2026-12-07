<?php

namespace App\Statistics;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The days a dashboard statistic covers, as the reader counts them: whole days in their time
 * zone, from the first day to the last, both included.
 *
 * Timestamps are stored in UTC, so a query bounds them with startUtc() and endUtc(). Daily
 * series are built from hourly buckets (see bucketShiftMinutes()), which lets each hour land on
 * the reader's day even across a daylight-saving change.
 */
final class StatisticsPeriod
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 366;

    private const DATE = 'Y-m-d';

    private const DATETIME = 'Y-m-d H:i:s';

    /**
     * @param CarbonImmutable $start the first moment of the first day, in $timezone
     * @param CarbonImmutable $end   the first moment of the day after the last day, in $timezone
     */
    private function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly string $timezone,
    ) {
    }

    /**
     * $first and $last are dates (Y-m-d) that are already validated. Without them the period is
     * the DEFAULT_DAYS days ending today.
     */
    public static function fromDates(?string $first, ?string $last, string $timezone, ?CarbonInterface $now = null): self
    {
        $today = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $end   = $last ? CarbonImmutable::createFromFormat('!' . self::DATE, $last, $timezone) : $today;
        $start = $first ? CarbonImmutable::createFromFormat('!' . self::DATE, $first, $timezone) : $end->subDays(self::DEFAULT_DAYS - 1);

        return new self($start, $end->addDay(), $timezone);
    }

    /**
     * The same number of days, ending the day before this period starts.
     */
    public function previous(): self
    {
        return new self($this->start->subDays($this->days()), $this->start, $this->timezone);
    }

    public function days(): int
    {
        // Counted on dates, not hours: a day with a daylight-saving change is still one day.
        return count($this->dates());
    }

    public function firstDate(): string
    {
        return $this->start->format(self::DATE);
    }

    public function lastDate(): string
    {
        return $this->end->subDay()->format(self::DATE);
    }

    public function startUtc(): string
    {
        return $this->start->utc()->format(self::DATETIME);
    }

    /**
     * Exclusive: the first moment after the period.
     */
    public function endUtc(): string
    {
        return $this->end->utc()->format(self::DATETIME);
    }

    /**
     * Each day of the period, in order.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        $dates = [];
        for ($day = $this->start; $day->lessThan($this->end); $day = $day->addDay()) {
            $dates[] = $day->format(self::DATE);
        }

        return $dates;
    }

    /**
     * @return array<string, int> each day of the period, mapped to 0
     */
    public function emptySeries(): array
    {
        return array_fill_keys($this->dates(), 0);
    }

    /**
     * Minutes to add to a UTC time before cutting it to the hour, so that each hourly bucket
     * falls on one day of the reader's: 30 for India (UTC+5:30), 45 for Nepal, 0 for whole-hour
     * zones. Taken at the start of the period; no zone moves its offset by part of an hour.
     */
    public function bucketShiftMinutes(): int
    {
        $offsetMinutes = intdiv($this->start->getOffset(), 60);

        // Kept in 0..59 for zones behind UTC too: -9:30 needs 30, as -10:00 + 0:30.
        return ($offsetMinutes % 60 + 60) % 60;
    }

    /**
     * The reader's date of an hourly bucket made with bucketShiftMinutes(): the UTC hour,
     * shifted by that many minutes, as "Y-m-d H:00:00".
     */
    public function dateOfBucket(string $bucket): string
    {
        return CarbonImmutable::createFromFormat(self::DATETIME, $bucket, 'UTC')
            ->subMinutes($this->bucketShiftMinutes())
            ->setTimezone($this->timezone)
            ->format(self::DATE);
    }

    /**
     * A stored UTC timestamp as an ISO 8601 time in the reader's zone.
     */
    public function localTime(mixed $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $utc, 'UTC')->setTimezone($this->timezone)->toIso8601String();
    }

    /**
     * Today in the reader's zone, for "is this invoice past due".
     */
    public function today(?CarbonInterface $now = null): string
    {
        return CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($this->timezone)->format(self::DATE);
    }

    public function toArray(): array
    {
        $previous = $this->previous();

        return [
            'start'    => $this->firstDate(),
            'end'      => $this->lastDate(),
            'days'     => $this->days(),
            'timezone' => $this->timezone,
            'previous' => ['start' => $previous->firstDate(), 'end' => $previous->lastDate()],
        ];
    }
}
