<?php

namespace App\Controller;

use App\Entity\Calendar;
use App\Exception\BookingException;
use App\Service\Availability;
use App\Service\BookingService;
use App\Service\Input;
use App\Service\OtpService;
use App\Service\PhoneNormalizer;
use App\Service\SlotView;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/c/{code}', requirements: ['code' => '[a-z0-9]{10}'])]
class PublicCalendarController extends BaseController
{
    public function __construct(private Availability $availability)
    {
    }

    #[Route('', name: 'calendar', methods: 'GET')]
    public function show(#[MapEntity(mapping: ['code' => 'code'])] Calendar $calendar, Request $request): Response
    {
        $days = $this->availability->window($calendar->getId());

        return $this->render('public/calendar.html.twig', [
            'calendar' => $calendar,
            'days' => $days,
            'date' => self::pickDate($days, $request->query->getString('date')),
        ]);
    }

    #[Route('/book', name: 'book', methods: ['GET', 'POST'])]
    public function book(#[MapEntity(mapping: ['code' => 'code'])] Calendar $calendar, Request $request, BookingService $bookings, OtpService $otp, PhoneNormalizer $phones): Response
    {
        $at = SlotView::parseKey($request->query->getString('at')) ?? throw $this->createNotFoundException();
        $back = ['code' => $calendar->getCode(), 'date' => $at->setTimezone($calendar->getTimezone())->format('Y-m-d')];
        $slot = $this->availability->slotAt($calendar->getId(), $at);
        if (!$slot?->isBookable()) {
            $this->addFlash('danger', 'Свободных мест на это время уже нет. Выберите другое.');

            return $this->redirectToRoute('calendar', $back);
        }
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $in = $request->request;
            try {
                if ($user = $this->user()) {
                    $booking = $bookings->book($calendar, $user, $at, $user->getFirstName(), $user->getLastName());

                    return $this->redirectToRoute('my', ['done' => $booking->getId()]);
                }
                if (!$in->has('consent')) {
                    throw new BookingException('Нужно согласие на обработку данных.');
                }
                $pending = [
                    'type' => 'booking',
                    'first_name' => Input::required($in->getString('first_name'), 'Имя'),
                    'last_name' => Input::required($in->getString('last_name'), 'Фамилия'),
                    'phone' => $phones->normalize($in->getString('phone')),
                    'calendar' => $calendar->getId(),
                    'at' => $slot->key(),
                ];
                $otp->issue($pending['phone']);
                $request->getSession()->set(AuthController::PENDING, $pending);

                return $this->redirectToRoute('verify');
            } catch (BookingException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('public/book.html.twig', [
            'calendar' => $calendar, 'slot' => $slot, 'back' => $back, 'form' => $request->request->all(), 'error' => $error ?? null,
        ], new Response(status: isset($error) ? 422 : 200));
    }

    /** Запрошенная дата, иначе ближайшая со свободными местами. */
    public static function pickDate(array $days, string $wanted): string
    {
        if (isset($days[$wanted])) {
            return $wanted;
        }
        foreach ($days as $date => $slots) {
            if (array_filter($slots, static fn (SlotView $s) => $s->isBookable())) {
                return $date;
            }
        }

        return array_key_first($days);
    }
}
