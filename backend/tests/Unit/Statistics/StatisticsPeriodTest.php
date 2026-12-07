<?php

namespace Tests\Unit\Statistics;

use App\Statistics\StatisticsPeriod;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatisticsPeriodTest extends TestCase
{
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-07 22:30:00', 'UTC');
    }

    public function test_by_default_it_is_the_last_30_days_up_to_the_readers_today(): void
    {
        // 22:30 UTC is already 8 December in Riyadh (UTC+3).
        $period = StatisticsPeriod::fromDates(null, null, 'Asia/Riyadh', $this->now());

        $this->assertSame('2026-11-09', $period->firstDate());
        $this->assertSame('2026-12-08', $period->lastDate());
        $this->assertSame(30, $period->days());
        $this->assertSame('2026-11-08 21:00:00', $period->startUtc());
        $this->assertSame('2026-12-08 21:00:00', $period->endUtc());
    }

    public function test_the_given_days_are_both_included(): void
    {
        $period = StatisticsPeriod::fromDates('2026-12-01', '2026-12-07', 'Asia/Riyadh', $this->now());

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07'], $period->dates());
        $this->assertSame(array_fill_keys($period->dates(), 0), $period->emptySeries());
        $this->assertSame('2026-11-30 21:00:00', $period->startUtc());
        $this->assertSame('2026-12-07 21:00:00', $period->endUtc());
    }

    public function test_the_previous_period_has_as_many_days_and_ends_the_day_before(): void
    {
        $previous = StatisticsPeriod::fromDates('2026-12-01', '2026-12-07', 'UTC', $this->now())->previous();

        $this->assertSame(['2026-11-24', '2026-11-30'], [$previous->firstDate(), $previous->lastDate()]);
        $this->assertSame(7, $previous->days());
    }

    public function test_a_day_with_a_clock_change_is_still_one_day(): void
    {
        // New York moves its clocks forward on 8 March 2026: that day has 23 hours.
        $period = StatisticsPeriod::fromDates('2026-03-07', '2026-03-09', 'America/New_York', $this->now());

        $this->assertSame(3, $period->days());
        $this->assertSame('2026-03-07 05:00:00', $period->startUtc());
        $this->assertSame('2026-03-10 04:00:00', $period->endUtc(), 'midnight after the change is UTC-4');
        $this->assertSame('2026-03-08', $period->dateOfBucket('2026-03-09 03:00:00'), '23:00 on the 8th, summer time');
        $this->assertSame('2026-03-09', $period->dateOfBucket('2026-03-09 04:00:00'));
        $this->assertSame('2026-03-07', $period->dateOfBucket('2026-03-08 04:00:00'), '23:00 on the 7th, winter time');
        $this->assertSame('2026-03-08', $period->dateOfBucket('2026-03-08 05:00:00'));
    }

    #[DataProvider('zones')]
    public function test_hourly_buckets_are_shifted_onto_the_readers_days(string $timezone, int $shift, string $bucket, string $date): void
    {
        $period = StatisticsPeriod::fromDates('2026-12-01', '2026-12-07', $timezone, $this->now());

        $this->assertSame($shift, $period->bucketShiftMinutes());
        $this->assertSame($date, $period->dateOfBucket($bucket));
    }

    public static function zones(): array
    {
        return [
            // 18:30 UTC is midnight in India, so the bucket of 18:30-19:29 UTC, shifted by
            // 30 minutes, starts at 19:00 and belongs to the next day.
            'India, +5:30, before midnight' => ['Asia/Kolkata', 30, '2026-12-01 18:00:00', '2026-12-01'],
            'India, +5:30, after midnight'  => ['Asia/Kolkata', 30, '2026-12-01 19:00:00', '2026-12-02'],
            'Nepal, +5:45'                  => ['Asia/Kathmandu', 45, '2026-12-01 19:00:00', '2026-12-02'],
            'Newfoundland, -3:30'           => ['America/St_Johns', 30, '2026-12-02 04:00:00', '2026-12-02'],
            'Newfoundland, before midnight' => ['America/St_Johns', 30, '2026-12-02 03:00:00', '2026-12-01'],
            'Riyadh, +3'                    => ['Asia/Riyadh', 0, '2026-12-01 21:00:00', '2026-12-02'],
            'UTC'                           => ['UTC', 0, '2026-12-01 23:00:00', '2026-12-01'],
        ];
    }

    public function test_times_are_shown_in_the_readers_zone(): void
    {
        $period = StatisticsPeriod::fromDates('2026-12-01', '2026-12-07', 'Asia/Riyadh', $this->now());

        $this->assertSame('2026-12-01T01:30:00+03:00', $period->localTime('2026-11-30 22:30:00'));
        $this->assertNull($period->localTime(null));
        $this->assertNull($period->localTime(''));
        $this->assertSame('2026-12-08', $period->today($this->now()));
    }

    public function test_it_describes_itself(): void
    {
        $this->assertSame([
            'start'    => '2026-12-01',
            'end'      => '2026-12-07',
            'days'     => 7,
            'timezone' => 'Asia/Riyadh',
            'previous' => ['start' => '2026-11-24', 'end' => '2026-11-30'],
        ], StatisticsPeriod::fromDates('2026-12-01', '2026-12-07', 'Asia/Riyadh', $this->now())->toArray());
    }
}
