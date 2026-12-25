<?php

namespace App\Service;

use App\Entity\Booking;
use App\Entity\Calendar;
use App\Entity\User;
use App\Exception\BookingException;
use Doctrine\ORM\EntityManagerInterface;

class BookingService
{
    public function __construct(
        private EntityManagerInterface $em,
        private CalendarLock $lock,
        private Availability $availability,
        private WebhookPublisher $webhooks,
    ) {
    }

    public function book(Calendar $calendar, User $client, \DateTimeImmutable $startsAt, string $firstName, string $lastName): Booking
    {
        return $this->lock->run($calendar, function () use ($calendar, $client, $startsAt, $firstName, $lastName) {
            $slot = $this->freeSlot($calendar, $client, $startsAt);
            $booking = new Booking($calendar, $client, $slot, $firstName, $lastName);
            $this->em->persist($booking);
            $this->webhooks->booking('booking.created', $booking);

            return $booking;
        });
    }

    public function move(Booking $booking, \DateTimeImmutable $startsAt): void
    {
        $this->lock->run($booking->getCalendar(), function () use ($booking, $startsAt) {
            $this->assertEditable($booking);
            if ($booking->getStartsAt() == $startsAt) {
                throw new BookingException('Вы уже записаны на это время.');
            }
            $slot = $this->freeSlot($booking->getCalendar(), $booking->getClient(), $startsAt, $booking);
            $previous = $booking->getStartsAt();
            $booking->moveTo($slot);
            $this->webhooks->booking('booking.rescheduled', $booking, $previous);
        });
    }

    /** @param 'client'|'admin' $by */
    public function cancel(Booking $booking, string $by): void
    {
        $this->lock->run($booking->getCalendar(), function () use ($booking, $by) {
            $this->assertEditable($booking);
            $booking->cancel($by);
            $this->webhooks->booking('booking.cancelled', $booking);
        });
    }

    private function freeSlot(Calendar $calendar, User $client, \DateTimeImmutable $startsAt, ?Booking $except = null): SlotView
    {
        $slot = $this->availability->slotAt($calendar->getId(), $startsAt, $except)
            ?? throw new BookingException('Этого времени нет в расписании. Выберите другое.');
        if ($this->em->getRepository(Booking::class)->hasActive($calendar, $client, $startsAt)) {
            throw new BookingException('Вы уже записаны на это время.');
        }
        if (!$slot->isBookable()) {
            throw new BookingException('Свободных мест на это время уже нет. Выберите другое.');
        }

        return $slot;
    }

    private function assertEditable(Booking $booking): void
    {
        $this->em->refresh($booking); // состояние после получения блокировки
        if (!$booking->isEditable()) {
            throw new BookingException('Изменить можно только активную запись, которая еще не началась.');
        }
    }
}
