<?php

namespace App\Controller;

use App\Entity\Calendar;
use App\Exception\BookingException;
use App\Security\PhoneAuthenticator;
use App\Service\BookingService;
use App\Service\Input;
use App\Service\OtpService;
use App\Service\PhoneNormalizer;
use App\Service\SlotView;
use App\Service\UserDirectory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Вход, регистрация и запись нового клиента используют один и тот же шаг с кодом.
 * Что сделать после проверки, лежит в сессии под ключом PENDING.
 */
class AuthController extends BaseController
{
    public const PENDING = 'pending_action';

    public function __construct(private OtpService $otp, private PhoneNormalizer $phones, private UserDirectory $users)
    {
    }

    #[Route('/', name: 'home', methods: 'GET')]
    public function home(): Response
    {
        return $this->user() ? $this->afterLogin() : $this->render('public/home.html.twig');
    }

    #[Route('/privacy', name: 'privacy', methods: 'GET')]
    public function privacy(): Response
    {
        return $this->render('public/privacy.html.twig');
    }

    #[Route('/register', name: 'register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if ($this->user()?->getCalendar()) {
            return $this->redirectToRoute('admin');
        }
        $form = $request->request->all();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                if (empty($form['consent'])) {
                    throw new BookingException('Нужно согласие на обработку данных.');
                }

                return $this->askCode($request, [
                    'type' => 'register',
                    'first_name' => Input::required($request->request->getString('first_name'), 'Имя'),
                    'last_name' => Input::required($request->request->getString('last_name'), 'Фамилия'),
                    'business_name' => Input::optional($request->request->getString('business_name'), 'Название бизнеса', 150),
                    'phone' => $this->phones->normalize($request->request->getString('phone')),
                ]);
            } catch (BookingException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('auth/register.html.twig', ['form' => $form, 'error' => $error ?? null], new Response(status: isset($error) ? 422 : 200));
    }

    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        if ($this->user()) {
            return $this->afterLogin();
        }
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                return $this->askCode($request, ['type' => 'login', 'phone' => $this->phones->normalize($request->request->getString('phone'))]);
            } catch (BookingException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('auth/login.html.twig', ['phone' => $request->request->getString('phone'), 'error' => $error ?? null], new Response(status: isset($error) ? 422 : 200));
    }

    #[Route('/verify', name: 'verify', methods: ['GET', 'POST'])]
    public function verify(Request $request, Security $security, EntityManagerInterface $em, BookingService $bookings): Response
    {
        $session = $request->getSession();
        $pending = $session->get(self::PENDING);
        if (!$pending) {
            return $this->redirectToRoute('login');
        }
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                if ($request->request->has('resend')) {
                    $this->otp->issue($pending['phone']);
                    $this->addFlash('success', 'Новый код отправлен.');

                    return $this->redirectToRoute('verify');
                }
                $this->otp->verify($pending['phone'], $request->request->getString('code'));
                $session->remove(self::PENDING);

                return $this->complete($pending, $security, $em, $bookings);
            } catch (BookingException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('auth/verify.html.twig', ['pending' => $pending, 'error' => $error ?? null], new Response(status: isset($error) ? 422 : 200));
    }

    /** Телефон подтвержден: входим и завершаем начатое. */
    private function complete(array $p, Security $security, EntityManagerInterface $em, BookingService $bookings): Response
    {
        $user = 'login' === $p['type']
            ? $this->users->find($p['phone'])
            : $this->users->findOrCreate($p['phone'], $p['first_name'], $p['last_name'], true);
        if (!$user) {
            $this->addFlash('warning', 'С этим номером еще никто не регистрировался. Создайте календарь или запишитесь по ссылке от администратора.');

            return $this->redirectToRoute('register');
        }
        if ('register' === $p['type'] && !$user->getCalendar()) {
            $em->persist(new Calendar($user, $p['business_name']));
            $em->flush();
        } elseif ('register' === $p['type']) {
            $this->addFlash('warning', 'Этот номер уже зарегистрирован, вы вошли в существующий календарь.');
        }
        $security->login($user, PhoneAuthenticator::class, 'main');

        if ('booking' !== $p['type']) {
            return $this->afterLogin();
        }
        $calendar = $em->find(Calendar::class, $p['calendar']);
        $at = SlotView::parseKey($p['at']);
        try {
            $booking = $bookings->book($calendar, $user, $at, $p['first_name'], $p['last_name']);

            return $this->redirectToRoute('my', ['done' => $booking->getId()]);
        } catch (BookingException $e) {
            // Место могли занять, пока клиент вводил код
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('calendar', ['code' => $calendar->getCode(), 'date' => $at->setTimezone($calendar->getTimezone())->format('Y-m-d')]);
        }
    }

    private function askCode(Request $request, array $pending): Response
    {
        $this->otp->issue($pending['phone']);
        $request->getSession()->set(self::PENDING, $pending);

        return $this->redirectToRoute('verify');
    }

    private function afterLogin(): Response
    {
        return $this->redirectToRoute($this->user()?->getCalendar() ? 'admin' : 'my');
    }
}
