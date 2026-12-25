<?php

namespace App\Service;

use App\Entity\Booking;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Свободные места. Всегда читает базу напрямую, минуя кеш сущностей Doctrine:
 * внутри транзакции записи данные должны быть свежими, а не загруженными до блокировки.
 */
class Availability
{
    public function __construct(private Connection $db, private SlotGenerator $generator)
    {
    }

    /** @return array<string, list<SlotView>> дата => слоты, для всего окна записи */
    public function window(int $calendarId): array
    {
        $calendar = $this->calendar($calendarId);
        $today = $this->now()->setTimezone($calendar['tz']);
        $dates = [];
        for ($d = 0; $d < $calendar['horizon_days']; ++$d) {
            $dates[] = $today->modify("+$d days")->format('Y-m-d');
        }

        return $this->build($calendarId, $calendar, $dates);
    }

    /** Слот, если это время есть в расписании и входит в окно записи. */
    public function slotAt(int $calendarId, \DateTimeImmutable $startsAt, ?Booking $except = null): ?SlotView
    {
        $calendar = $this->calendar($calendarId);
        $today = $this->now()->setTimezone($calendar['tz']);
        $date = $startsAt->setTimezone($calendar['tz'])->format('Y-m-d');
        if ($date < $today->format('Y-m-d') || $date >= $today->modify('+'.$calendar['horizon_days'].' days')->format('Y-m-d')) {
            return null;
        }
        foreach ($this->build($calendarId, $calendar, [$date], $except)[$date] as $slot) {
            if ($slot->startsAt == $startsAt) {
                return $slot;
            }
        }

        return null;
    }

    private function build(int $calendarId, array $calendar, array $dates, ?Booking $except = null): array
    {
        $intervals = array_map(static fn (array $r) => ['weekday' => (int) $r['weekday'], 'start_minute' => (int) $r['start_minute'], 'end_minute' => (int) $r['end_minute'], 'capacity' => (int) $r['capacity']] + $r,
            $this->db->fetchAllAssociative('SELECT weekday, start_minute, end_minute, format, capacity, title FROM working_intervals WHERE calendar_id = ?', [$calendarId]));
        $closed = $this->db->fetchAllAssociative('SELECT date_from, date_to FROM closed_periods WHERE calendar_id = ?', [$calendarId]);
        $taken = $this->taken($calendarId, $calendar['tz'], $dates, $except);
        $now = $this->now();

        $result = [];
        foreach ($dates as $date) {
            $result[$date] = [];
            foreach ($closed as $period) {
                if ($date >= $period['date_from'] && $date <= $period['date_to']) {
                    continue 2;
                }
            }
            foreach ($this->generator->forDate($date, $calendar['tz'], $intervals) as $slot) {
                $ts = $slot->startsAt->getTimestamp();
                $blocked = $slot->startsAt <= $now;
                foreach ($taken as $other => $count) {
                    // Расписание сдвинули, а старая запись осталась: одно и то же время дважды не продаем
                    if ($other !== $ts && abs($other - $ts) < Booking::MINUTES * 60) {
                        $blocked = true;
                    }
                }
                $result[$date][] = $slot->occupied($taken[$ts] ?? 0, $blocked);
            }
        }

        return $result;
    }

    /** @return array<int, int> метка времени => число активных записей */
    private function taken(int $calendarId, \DateTimeZone $tz, array $dates, ?Booking $except): array
    {
        $rows = $this->db->fetchAllKeyValue(
            "SELECT EXTRACT(EPOCH FROM starts_at)::bigint, COUNT(*) FROM bookings
             WHERE calendar_id = :c AND status = 'active' AND starts_at > :from AND starts_at < :to AND (:except::uuid IS NULL OR id <> :except::uuid)
             GROUP BY starts_at",
            [
                'c' => $calendarId,
                'from' => new \DateTimeImmutable($dates[0].' 00:00 -1 day', $tz),
                'to' => new \DateTimeImmutable(end($dates).' 00:00 +2 days', $tz),
                'except' => $except?->getId()->toRfc4122(),
            ],
            ['from' => Types::DATETIMETZ_IMMUTABLE, 'to' => Types::DATETIMETZ_IMMUTABLE],
        );

        return array_map('intval', $rows);
    }

    private function calendar(int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT timezone, horizon_days FROM calendars WHERE id = ?', [$id]);

        return ['tz' => new \DateTimeZone($row['timezone']), 'horizon_days' => (int) $row['horizon_days']];
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
