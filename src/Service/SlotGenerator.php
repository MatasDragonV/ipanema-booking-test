<?php

namespace App\Service;

use App\Entity\Booking;
use App\Enum\Format;

/** Режет рабочие интервалы дня на слоты по 60 минут. Остаток короче часа не предлагается. */
final class SlotGenerator
{
    /**
     * @param iterable<array{weekday: int, start_minute: int, end_minute: int, format: string, capacity: int, title: ?string}> $intervals
     *
     * @return list<SlotView>
     */
    public function forDate(string $date, \DateTimeZone $tz, iterable $intervals): array
    {
        $weekday = (int) (new \DateTimeImmutable($date, $tz))->format('N');
        $slots = [];
        foreach ($intervals as $i) {
            if ($i['weekday'] !== $weekday) {
                continue;
            }
            for ($m = $i['start_minute']; $m + Booking::MINUTES <= $i['end_minute']; $m += Booking::MINUTES) {
                $local = \sprintf('%s %02d:%02d', $date, intdiv($m, 60), $m % 60);
                $start = new \DateTimeImmutable($local, $tz);
                // При переводе часов такого местного времени может не быть
                if ($start->format('Y-m-d H:i') !== $local) {
                    continue;
                }
                $slots[] = new SlotView($start, Format::from($i['format']), $i['capacity'], $i['title']);
            }
        }
        usort($slots, static fn (SlotView $a, SlotView $b) => $a->startsAt <=> $b->startsAt);

        return $slots;
    }
}
