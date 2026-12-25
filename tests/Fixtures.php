<?php

namespace App\Tests;

use App\Entity\Calendar;
use App\Entity\User;
use App\Service\Availability;
use App\Service\ScheduleService;
use App\Service\SlotView;
use App\Service\UserDirectory;
use Doctrine\ORM\EntityManagerInterface;

trait Fixtures
{
    private static int $phone = 0;

    private function reset(): void
    {
        $this->em()->getConnection()->executeStatement('TRUNCATE users, calendars, working_intervals, closed_periods, bookings, otp_codes, webhook_deliveries, webhook_receipts, messenger_messages RESTART IDENTITY CASCADE');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function person(string $first = 'Анна'): User
    {
        return static::getContainer()->get(UserDirectory::class)->findOrCreate('+7999'.str_pad((string) ++self::$phone, 7, '0', \STR_PAD_LEFT), $first, 'Тестова', true);
    }

    /** Каждый день 10:00-12:00 индивидуально, 18:00-20:00 группа */
    private function studio(int $capacity = 5, ?array $intervals = null): Calendar
    {
        $calendar = new Calendar($this->person('Админ'), 'Студия');
        $this->em()->persist($calendar);
        $this->em()->flush();
        $this->schedule($calendar, $intervals ?? array_merge(...array_map(static fn ($d) => [
            ['weekday' => $d, 'start' => '10:00', 'end' => '12:00', 'format' => 'individual'],
            ['weekday' => $d, 'start' => '18:00', 'end' => '20:00', 'format' => 'group', 'capacity' => $capacity, 'title' => 'Латина'],
        ], range(1, 7))));

        return $calendar;
    }

    private function schedule(Calendar $calendar, array $intervals): void
    {
        static::getContainer()->get(ScheduleService::class)->save($calendar, ['business_name' => 'Студия', 'timezone' => 'Europe/Moscow', 'horizon' => 14, 'intervals' => $intervals]);
    }

    private function at(string $time, int $days = 2): \DateTimeImmutable
    {
        return new \DateTimeImmutable(\sprintf('%+d days %s', $days, $time), new \DateTimeZone('Europe/Moscow'));
    }

    private function slot(Calendar $calendar, \DateTimeImmutable $at): ?SlotView
    {
        return static::getContainer()->get(Availability::class)->slotAt($calendar->getId(), $at);
    }
}
