<?php

namespace App\Controller;

use App\Entity\Booking;
use App\Exception\BookingException;
use App\Repository\BookingRepository;
use App\Service\Availability;
use App\Service\BookingService;
use App\Service\Input;
use App\Service\PhoneNormalizer;
use App\Service\ScheduleService;
use App\Service\SlotView;
use App\Service\UserDirectory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route('/admin')]
class AdminController extends BaseController
{
    #[Route('', name: 'admin', methods: 'GET')]
    public function index(): Response
    {
        return $this->redirectToRoute($this->calendar()->getCode() ? 'admin_bookings' : 'admin_schedule');
    }

    #[Route('/schedule', name: 'admin_schedule', methods: ['GET', 'POST'])]
    public function schedule(Request $request, ScheduleService $schedule): Response
    {
        $calendar = $this->calendar();
        $first = null === $calendar->getCode();
        $form = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $schedule->save($calendar, $request->request->all());
                $this->addFlash('success', $first ? 'Готово! Отправьте ссылку клиентам.' : 'Расписание сохранено.');

                return $this->redirectToRoute('admin_schedule');
            } catch (BookingException $e) {
                $error = $e->getMessage();
                $form = $request->request->all(); // введенное не теряем
            }
        }

        return $this->render('admin/schedule.html.twig', [
            'calendar' => $calendar, 'days' => ScheduleService::DAYS, 'error' => $error ?? null,
            'settings' => [
                'business_name' => $form['business_name'] ?? $calendar->getBusinessName(),
                'timezone' => $form['timezone'] ?? $calendar->getTimezone()->getName(),
                'horizon' => (int) ($form['horizon'] ?? $calendar->getHorizonDays()),
            ],
            'intervals' => $form ? array_values($form['intervals'] ?? []) : $this->intervals($first),
            'timezones' => \DateTimeZone::listIdentifiers(\DateTimeZone::EUROPE | \DateTimeZone::ASIA),
        ], new Response(status: isset($error) ? 422 : 200));
    }

    #[Route('/closed', name: 'admin_close', methods: 'POST')]
    public function close(Request $request, ScheduleService $schedule, BookingRepository $bookings): Response
    {
        $this->checkCsrf($request);
        $in = $request->request;
        try {
            [$from, $to] = [$in->getString('from'), $in->getString('to') ?: $in->getString('from')];
            $schedule->close($this->calendar(), $from, $to, $in->getString('reason'));
            $tz = $this->calendar()->getTimezone();
            $affected = \count(array_filter($bookings->ofCalendar($this->calendar(), true), static function (Booking $b) use ($from, $to, $tz) {
                $d = $b->getStartsAt()->setTimezone($tz)->format('Y-m-d');

                return $d >= $from && $d <= $to;
            }));
            $this->addFlash('success', 'Дни закрыты для новых записей.');
            if ($affected) {
                $this->addFlash('warning', "На эти дни уже есть записи: $affected. Они остались в силе, при необходимости отмените их в разделе «Записи».");
            }
        } catch (BookingException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('admin_schedule', ['_fragment' => 'closed']);
    }

    #[Route('/closed/{id}/delete', name: 'admin_reopen', requirements: ['id' => '\d+'], methods: 'POST')]
    public function reopen(int $id, Request $request, ScheduleService $schedule): Response
    {
        $this->checkCsrf($request);
        $schedule->reopen($this->calendar(), $id);

        return $this->redirectToRoute('admin_schedule', ['_fragment' => 'closed']);
    }

    #[Route('/bookings', name: 'admin_bookings', methods: 'GET')]
    public function bookings(Request $request, BookingRepository $bookings, Availability $availability): Response
    {
        $calendar = $this->calendar();
        $past = 'past' === $request->query->get('view');
        $groups = [];
        foreach ($bookings->ofCalendar($calendar, !$past) as $b) {
            $at = $b->getStartsAt()->setTimezone($calendar->getTimezone());
            $groups[$at->format('Y-m-d')][$at->format('H:i')][] = $b;
        }
        $capacity = [];
        if (!$past) {
            foreach ($availability->window($calendar->getId()) as $date => $slots) {
                foreach ($slots as $s) {
                    $capacity[$date.$s->startsAt->format('H:i')] = $s->capacity;
                }
            }
        }

        return $this->render('admin/bookings.html.twig', ['calendar' => $calendar, 'groups' => $groups, 'past' => $past, 'capacity' => $capacity]);
    }

    /** Клиент позвонил: администратор записывает его сам, код не нужен. */
    #[Route('/bookings/new', name: 'admin_book', methods: ['GET', 'POST'])]
    public function book(Request $request, Availability $availability, BookingService $service, UserDirectory $users, PhoneNormalizer $phones): Response
    {
        $calendar = $this->calendar();
        if (!$calendar->getCode()) {
            return $this->redirectToRoute('admin_schedule');
        }
        $in = $request->request;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $first = Input::required($in->getString('first_name'), 'Имя');
                $last = Input::required($in->getString('last_name'), 'Фамилия');
                $phone = $phones->normalize($in->getString('phone'));
                $at = SlotView::parseKey($in->getString('at')) ?? throw new BookingException('Выберите время.');
                try {
                    $service->book($calendar, $users->findOrCreate($phone, $first, $last, false), $at, $first, $last);
                } catch (BookingException $e) {
                    throw new BookingException(str_replace('Вы уже записаны', 'Этот клиент уже записан', $e->getMessage()));
                }
                $this->addFlash('success', 'Клиент записан.');

                return $this->redirectToRoute('admin_bookings');
            } catch (BookingException $e) {
                $error = $e->getMessage();
            }
        }
        $days = $availability->window($calendar->getId());

        return $this->render('admin/book.html.twig', [
            'calendar' => $calendar, 'days' => $days, 'form' => $in->all(), 'error' => $error ?? null,
            'date' => PublicCalendarController::pickDate($days, $request->query->getString('date')),
        ], new Response(status: isset($error) ? 422 : 200));
    }

    #[Route('/bookings/{id}/cancel', name: 'admin_cancel', requirements: ['id' => Requirement::UUID], methods: 'POST')]
    public function cancel(Booking $booking, Request $request, BookingService $service): Response
    {
        if ($booking->getCalendar()->getId() !== $this->calendar()->getId()) {
            throw $this->createNotFoundException();
        }
        $this->checkCsrf($request);
        try {
            $service->cancel($booking, 'admin');
            $this->addFlash('success', 'Запись отменена.');
        } catch (BookingException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('admin_bookings');
    }

    #[Route('/bookings.csv', name: 'admin_export', methods: 'GET')]
    public function export(BookingRepository $bookings): Response
    {
        $calendar = $this->calendar();
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\u{FEFF}"); // чтобы Excel распознал кодировку
        fputcsv($out, ['Дата', 'Время', 'Формат', 'Занятие', 'Имя', 'Фамилия', 'Телефон', 'Статус'], ';', '"', '');
        // Имя вводит посторонний: не даем Excel принять его за формулу
        $safe = static fn (?string $s) => null !== $s && preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : (string) $s;
        foreach ([true, false] as $upcoming) {
            foreach ($bookings->ofCalendar($calendar, $upcoming, 10000) as $b) {
                $at = $b->getStartsAt()->setTimezone($calendar->getTimezone());
                fputcsv($out, [$at->format('d.m.Y'), $at->format('H:i'), $b->getFormat()->label(), $safe($b->getTitle()), $safe($b->getFirstName()), $safe($b->getLastName()),
                    ltrim($b->getClient()->getPhone(), '+'), $b->isActive() ? 'Активна' : 'Отменена'], ';', '"', '');
            }
        }
        rewind($out);

        return new Response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="bookings.csv"']);
    }

    private function intervals(bool $first): array
    {
        $row = static fn (int $day, int $s, int $e, string $f, int $c, ?string $t) => [
            'weekday' => $day, 'start' => \sprintf('%02d:%02d', intdiv($s, 60), $s % 60), 'end' => \sprintf('%02d:%02d', intdiv($e, 60) % 24, $e % 60),
            'format' => $f, 'capacity' => $c, 'title' => $t,
        ];
        if ($first) { // разумная заготовка: можно сразу нажать «Сохранить»
            return array_map(static fn (int $d) => $row($d, 600, 1080, 'individual', 1, null), range(1, 5));
        }
        $rows = [];
        foreach ($this->calendar()->getIntervals() as $i) {
            $rows[] = $row($i->getWeekday(), $i->getStartMinute(), $i->getEndMinute(), $i->getFormat()->value, $i->getCapacity(), $i->getTitle());
        }

        return $rows;
    }
}
