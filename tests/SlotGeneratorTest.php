<?php

namespace App\Tests;

use App\Service\SlotGenerator;
use App\Service\SlotView;
use PHPUnit\Framework\TestCase;

class SlotGeneratorTest extends TestCase
{
    private static function times(string $date, string $tz, int $start, int $end, int $weekday): array
    {
        $rows = [['weekday' => $weekday, 'start_minute' => $start, 'end_minute' => $end, 'format' => 'group', 'capacity' => 5, 'title' => null]];

        return array_map(static fn (SlotView $s) => $s->startsAt->format('H:i'), (new SlotGenerator())->forDate($date, new \DateTimeZone($tz), $rows));
    }

    public function testRemainderShorterThanHourIsDropped(): void
    {
        self::assertSame(['10:00', '11:00'], self::times('2026-12-28', 'Europe/Moscow', 600, 750, 1));
    }

    public function testOtherWeekdayIsEmpty(): void
    {
        self::assertSame([], self::times('2026-12-29', 'Europe/Moscow', 600, 750, 1));
    }

    public function testIntervalUntilMidnight(): void
    {
        self::assertSame(['22:00', '23:00'], self::times('2026-12-28', 'Europe/Moscow', 1320, 1440, 1));
    }

    public function testHourSkippedByDaylightSaving(): void
    {
        // Берлин, 28 марта 2027: после 01:59 сразу 03:00
        self::assertSame(['01:00', '03:00'], self::times('2027-03-28', 'Europe/Berlin', 60, 240, 7));
    }
}
