<?php

namespace App\Service;

use App\Entity\Calendar;
use App\Entity\ClosedPeriod;
use App\Entity\WorkingInterval;
use App\Enum\Format;
use App\Exception\BookingException;

class ScheduleService
{
    public const MAX_CAPACITY = 100;
    public const DAYS = [1 => 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];

    public function __construct(private CalendarLock $lock)
    {
    }

    /** Заменяет расписание целиком. Уже сделанные записи не затрагиваются. */
    public function save(Calendar $calendar, array $form): void
    {
        $name = Input::optional($form['business_name'] ?? null, 'Название бизнеса', 150);
        $timezone = (string) ($form['timezone'] ?? '');
        if (!\in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new BookingException('Выберите часовой пояс из списка.');
        }
        $horizon = (int) ($form['horizon'] ?? 14);
        if (!\in_array($horizon, Calendar::HORIZONS, true)) {
            throw new BookingException('Выберите, на сколько дней вперед открыта запись.');
        }
        $intervals = $this->parseIntervals($calendar, \is_array($form['intervals'] ?? null) ? $form['intervals'] : []);

        $this->lock->run($calendar, function () use ($calendar, $name, $timezone, $horizon, $intervals) {
            $calendar->configure($name, $timezone, $horizon);
            $calendar->getIntervals()->clear();
            foreach ($intervals as $interval) {
                $calendar->getIntervals()->add($interval);
            }
            $calendar->publish();
        });
    }

    public function close(Calendar $calendar, string $from, string $to, ?string $reason): void
    {
        $to = $to ?: $from;
        foreach ([$from, $to] as $date) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date) {
                throw new BookingException('Укажите даты выходных.');
            }
        }
        if ($to < $from) {
            throw new BookingException('Последний день выходных раньше первого.');
        }
        $reason = Input::optional($reason, 'Комментарий');
        $this->lock->run($calendar, static fn () => $calendar->getClosedPeriods()->add(new ClosedPeriod($calendar, $from, $to, $reason)));
    }

    public function reopen(Calendar $calendar, int $id): void
    {
        $this->lock->run($calendar, static function () use ($calendar, $id) {
            foreach ($calendar->getClosedPeriods() as $period) {
                if ($period->getId() === $id) {
                    $calendar->getClosedPeriods()->removeElement($period);
                }
            }
        });
    }

    /** @return list<WorkingInterval> */
    private function parseIntervals(Calendar $calendar, array $rows): array
    {
        $byDay = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                throw new BookingException('Не удалось прочитать расписание.');
            }
            $day = (int) ($row['weekday'] ?? 0);
            if (!isset(self::DAYS[$day])) {
                throw new BookingException('Не удалось прочитать расписание.');
            }
            $label = self::DAYS[$day];
            $start = self::minutes($row['start'] ?? null);
            $end = self::minutes($row['end'] ?? null);
            if (null === $start || null === $end) {
                throw new BookingException("$label: укажите начало и конец.");
            }
            $end = 0 === $end ? 1440 : $end; // 00:00 в конце дня это полночь
            if ($end - $start < 60) {
                throw new BookingException("$label: интервал должен быть не короче 60 минут.");
            }
            $format = Format::tryFrom((string) ($row['format'] ?? '')) ?? throw new BookingException("$label: выберите формат.");
            $capacity = Format::Group === $format ? (int) ($row['capacity'] ?? 0) : 1;
            if (Format::Group === $format && ($capacity < 2 || $capacity > self::MAX_CAPACITY)) {
                throw new BookingException("$label: в группе может быть от 2 до ".self::MAX_CAPACITY.' участников.');
            }
            $byDay[$day][] = new WorkingInterval($calendar, $day, $start, $end, $format, $capacity, Input::optional($row['title'] ?? null, 'Название занятия'));
        }
        if (!$byDay) {
            throw new BookingException('Отметьте хотя бы один рабочий день.');
        }
        foreach ($byDay as $day => $list) {
            usort($list, static fn ($a, $b) => $a->getStartMinute() <=> $b->getStartMinute());
            for ($i = 1; $i < \count($list); ++$i) {
                if ($list[$i]->getStartMinute() < $list[$i - 1]->getEndMinute()) {
                    throw new BookingException(self::DAYS[$day].': интервалы пересекаются.');
                }
            }
        }

        return array_merge(...array_values($byDay));
    }

    private static function minutes(mixed $time): ?int
    {
        return \is_string($time) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m) ? $m[1] * 60 + (int) $m[2] : null;
    }
}
