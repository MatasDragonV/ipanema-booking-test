<?php

namespace App\Controller;

use App\Entity\Booking;
use App\Exception\BookingException;
use App\Repository\BookingRepository;
use App\Service\Availability;
use App\Service\BookingService;
use App\Service\SlotView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route('/my')]
class ClientController extends BaseController
{
    #[Route('', name: 'my', methods: 'GET')]
    public function index(BookingRepository $bookings, Request $request): Response
    {
        return $this->render('client/bookings.html.twig', [
            'upcoming' => $bookings->ofClient($this->user(), true),
            'history' => $bookings->ofClient($this->user(), false),
            'done' => $request->query->getString('done'),
        ]);
    }

    #[Route('/{id}/cancel', name: 'my_cancel', requirements: ['id' => Requirement::UUID], methods: 'POST')]
    public function cancel(Booking $booking, Request $request, BookingService $service): Response
    {
        $this->own($booking);
        $this->checkCsrf($request);
        try {
            $service->cancel($booking, 'client');
            $this->addFlash('success', 'Запись отменена, место освободилось.');
        } catch (BookingException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('my');
    }

    #[Route('/{id}/move', name: 'my_move', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function move(Booking $booking, Request $request, BookingService $service, Availability $availability): Response
    {
        $this->own($booking);
        if (!$booking->isEditable()) {
            return $this->redirectToRoute('my');
        }
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $service->move($booking, SlotView::parseKey($request->request->getString('at')) ?? throw new BookingException('Выберите новое время.'));
                $this->addFlash('success', 'Запись перенесена.');

                return $this->redirectToRoute('my');
            } catch (BookingException $e) {
                $this->addFlash('danger', $e->getMessage());

                return $this->redirectToRoute('my_move', ['id' => $booking->getId()]);
            }
        }
        $days = $availability->window($booking->getCalendar()->getId());

        return $this->render('client/move.html.twig', [
            'booking' => $booking, 'calendar' => $booking->getCalendar(), 'days' => $days,
            'date' => PublicCalendarController::pickDate($days, $request->query->getString('date')),
        ]);
    }

    /** Файл для календаря телефона */
    #[Route('/{id}/event.ics', name: 'my_ics', requirements: ['id' => Requirement::UUID], methods: 'GET')]
    public function ics(Booking $booking): Response
    {
        $this->own($booking);
        $esc = static fn (string $s) => addcslashes($s, '\\;,');
        $utc = static fn (\DateTimeImmutable $d) => $d->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $title = $booking->getCalendar()->getTitle().($booking->getTitle() ? ': '.$booking->getTitle() : '');
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//booking//RU', 'BEGIN:VEVENT',
            'UID:'.$booking->getId(), 'DTSTAMP:'.$utc($booking->getCreatedAt()),
            'DTSTART:'.$utc($booking->getStartsAt()), 'DTEND:'.$utc($booking->getEndsAt()),
            'SUMMARY:'.$esc($title), 'END:VEVENT', 'END:VCALENDAR',
        ];
        // RFC 5545: строка не длиннее 75 байт, продолжение начинается с пробела
        $body = implode("\r\n", array_map(static function (string $l): string {
            $parts = [];
            while (\strlen($l) > 73) {
                $parts[] = $cut = mb_strcut($l, 0, 73);
                $l = substr($l, \strlen($cut));
            }

            return implode("\r\n ", [...$parts, $l]);
        }, $lines))."\r\n";

        return new Response($body, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="booking.ics"']);
    }

    private function own(Booking $booking): void
    {
        // 404, а не 403: чужая запись не должна отличаться от несуществующей
        if ($booking->getClient()->getId() !== $this->user()->getId()) {
            throw $this->createNotFoundException();
        }
    }
}
