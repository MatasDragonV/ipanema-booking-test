<?php

namespace App\Tests;

use App\Entity\Booking;
use App\Exception\BookingException;
use App\Service\BookingService;
use App\Service\ScheduleService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

class BookingServiceTest extends KernelTestCase
{
    use Fixtures;

    private BookingService $service;

    protected function setUp(): void
    {
        $this->reset();
        $this->service = static::getContainer()->get(BookingService::class);
    }

    private function deny(callable $action, string $message): void
    {
        try {
            $action();
        } catch (BookingException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }
        self::fail('Ожидался отказ: '.$message);
    }

    public function testIndividualSlotTakesOneClient(): void
    {
        $c = $this->studio();
        $this->service->book($c, $this->person(), $this->at('10:00'), 'А', 'Б');
        $this->deny(fn () => $this->service->book($c, $this->person(), $this->at('10:00'), 'В', 'Г'), 'мест');
        self::assertTrue($this->slot($c, $this->at('11:00'))->isBookable());
    }

    /** 20 процессов одновременно претендуют на 5 мест. */
    public function testParallelRequestsNeverExceedCapacity(): void
    {
        $c = $this->studio(5);
        $go = microtime(true) + 4;
        $jobs = [];
        for ($i = 0; $i < 20; ++$i) {
            $p = new Process(['php', __DIR__.'/race_worker.php', (string) $c->getId(), (string) $this->person()->getId(), $this->at('18:00')->format(\DATE_ATOM), (string) $go]);
            $p->start();
            $jobs[] = $p;
        }
        $results = [];
        foreach ($jobs as $p) {
            $p->wait();
            $results[] = trim($p->getOutput().$p->getErrorOutput());
        }
        $counts = array_count_values($results);
        self::assertSame(['full' => 15, 'ok' => 5], [...['full' => 0, 'ok' => 0], ...$counts]);
        self::assertSame(5, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM bookings WHERE status = 'active'"));
        // Очередь webhook сошлась с записями: отказы событий не оставили
        self::assertSame(5, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
        self::assertSame(5, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM webhook_deliveries'));
    }

    public function testSameClientCannotBookTwice(): void
    {
        $c = $this->studio();
        $u = $this->person();
        $this->service->book($c, $u, $this->at('18:00'), 'А', 'Б');
        $this->deny(fn () => $this->service->book($c, $u, $this->at('18:00'), 'А', 'Б'), 'уже записаны');
    }

    public function testCancelReleasesPlace(): void
    {
        $c = $this->studio();
        $u = $this->person();
        $b = $this->service->book($c, $u, $this->at('10:00'), 'А', 'Б');
        $this->service->cancel($b, 'client');
        self::assertTrue($this->slot($c, $this->at('10:00'))->isBookable());
        $this->service->book($c, $this->person(), $this->at('10:00'), 'В', 'Г');
        $this->deny(fn () => $this->service->cancel($b, 'client'), 'активную');
    }

    public function testMoveFreesOldAndTakesNew(): void
    {
        $c = $this->studio();
        $b = $this->service->book($c, $this->person(), $this->at('10:00'), 'А', 'Б');
        $this->service->move($b, $this->at('18:00'));
        self::assertTrue($this->slot($c, $this->at('10:00'))->isBookable());
        self::assertSame(1, $this->slot($c, $this->at('18:00'))->taken);
        self::assertSame('Латина', $b->getTitle());
    }

    public function testMoveToFullSlotKeepsOldPlace(): void
    {
        $c = $this->studio();
        $b = $this->service->book($c, $this->person(), $this->at('10:00'), 'А', 'Б');
        $this->service->book($c, $this->person(), $this->at('11:00'), 'В', 'Г');
        $this->deny(fn () => $this->service->move($b, $this->at('11:00')), 'мест');
        self::assertSame(1, $this->slot($c, $this->at('10:00'))->taken);
    }

    public function testTimeOutsideScheduleAndWindowIsRejected(): void
    {
        $c = $this->studio();
        foreach ([$this->at('10:30'), $this->at('15:00'), $this->at('10:00', 14), $this->at('10:00', -1)] as $at) {
            $this->deny(fn () => $this->service->book($c, $this->person(), $at, 'А', 'Б'), 'нет в расписании');
        }
    }

    public function testScheduleChangeKeepsBookingsAndBlocksOverlap(): void
    {
        $c = $this->studio();
        $this->service->book($c, $this->person(), $this->at('10:00'), 'А', 'Б');
        $this->schedule($c, array_map(static fn ($d) => ['weekday' => $d, 'start' => '10:30', 'end' => '13:30', 'format' => 'individual'], range(1, 7)));
        self::assertSame(1, $this->em()->getRepository(Booking::class)->count([]));
        self::assertFalse($this->slot($c, $this->at('10:30'))->isBookable(), 'пересекается с записью на 10:00');
        self::assertTrue($this->slot($c, $this->at('11:30'))->isBookable());
    }

    public function testReducedCapacityClosesSlotButKeepsBookings(): void
    {
        $c = $this->studio(5);
        for ($i = 0; $i < 3; ++$i) {
            $this->service->book($c, $this->person(), $this->at('18:00'), 'А', 'Б');
        }
        $this->schedule($c, array_map(static fn ($d) => ['weekday' => $d, 'start' => '18:00', 'end' => '20:00', 'format' => 'group', 'capacity' => 2], range(1, 7)));
        self::assertFalse($this->slot($c, $this->at('18:00'))->isBookable());
        self::assertSame(3, $this->em()->getRepository(Booking::class)->count(['status' => 'active']));
    }

    public function testClosedDayHasNoSlots(): void
    {
        $c = $this->studio();
        $day = $this->at('10:00')->format('Y-m-d');
        static::getContainer()->get(ScheduleService::class)->close($c, $day, $day, null);
        self::assertNull($this->slot($c, $this->at('10:00')));
        self::assertNotNull($this->slot($c, $this->at('10:00', 3)));
    }

    public function testInvalidSchedulesAreRejected(): void
    {
        $c = $this->studio();
        $row = ['weekday' => 1, 'start' => '10:00', 'end' => '12:00', 'format' => 'individual'];
        $this->deny(fn () => $this->schedule($c, []), 'хотя бы один');
        $this->deny(fn () => $this->schedule($c, [['end' => '10:30'] + $row]), 'не короче 60');
        $this->deny(fn () => $this->schedule($c, [$row, ['start' => '11:00', 'end' => '13:00'] + $row]), 'пересекаются');
        $this->deny(fn () => $this->schedule($c, [['format' => 'group', 'capacity' => 1] + $row]), 'от 2 до');
    }

    public function testCodeOfLinkIsStable(): void
    {
        $c = $this->studio();
        $code = $c->getCode();
        self::assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $code);
        $this->schedule($c, [['weekday' => 1, 'start' => '10:00', 'end' => '12:00', 'format' => 'individual']]);
        self::assertSame($code, $c->getCode());
    }
}
