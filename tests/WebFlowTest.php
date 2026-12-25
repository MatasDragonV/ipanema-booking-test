<?php

namespace App\Tests;

use App\Entity\Booking;
use App\Service\BookingService;
use App\Service\OtpService;
use App\Service\SlotView;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Сценарии приемки через настоящие страницы. */
class WebFlowTest extends WebTestCase
{
    use Fixtures;

    private KernelBrowser $web;

    protected function setUp(): void
    {
        $this->web = self::createClient();
        $this->web->followRedirects();
        $this->reset();
    }

    private function code(string $button, string $code = '0000'): void
    {
        $this->web->submitForm($button, ['code' => $code]);
    }

    public function testAdministratorGetsLinkAndClientBooksByIt(): void
    {
        $this->web->request('GET', '/register');
        $this->web->submitForm('Получить код', ['first_name' => 'Олег', 'last_name' => 'Админов', 'phone' => '8 999 111-22-33', 'business_name' => 'Студия «Ритм»', 'consent' => '1']);
        $this->code('Войти', '1111');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Неверный код');
        $this->code('Войти');
        self::assertSelectorTextContains('h1', 'Когда вы работаете');

        $token = $this->web->getCrawler()->filter('#schedule input[name=_token]')->attr('value');
        $intervals = array_map(static fn ($d) => ['weekday' => $d, 'start' => '10:00', 'end' => '12:00', 'format' => 'group', 'capacity' => 2], range(1, 7));
        $this->web->request('POST', '/admin/schedule', ['_token' => $token, 'business_name' => 'Студия «Ритм»', 'timezone' => 'Europe/Moscow', 'horizon' => 14, 'intervals' => $intervals]);
        self::assertResponseIsSuccessful();
        $link = $this->web->getCrawler()->filter('.link-row input')->attr('value');
        self::assertMatchesRegularExpression('#/c/[a-z0-9]{10}$#', $link);

        $this->web->getCookieJar()->clear();
        $day = $this->at('10:00')->format('Y-m-d');
        $this->web->request('GET', $link.'?date='.$day);
        self::assertSelectorTextContains('h1', 'Студия «Ритм»');
        self::assertSelectorCount(2, 'a.slot');
        $this->web->click($this->web->getCrawler()->filter('a.slot')->first()->link());
        $this->web->submitForm('Получить код', ['first_name' => 'Анна', 'last_name' => 'Клиентова', 'phone' => '+7 999 222-33-44', 'consent' => '1']);
        self::assertSame(0, $this->em()->getRepository(Booking::class)->count([]), 'до ввода кода место не занято');
        $this->code('Подтвердить запись');
        self::assertSelectorTextContains('.alert-success', 'Вы записаны');
        self::assertSelectorTextContains('.item', 'Студия «Ритм»');

        $this->web->submitForm('Отменить');
        self::assertSelectorTextContains('.alert-success', 'Запись отменена');
        self::assertTrue($this->em()->getRepository(Booking::class)->findOneBy([])->getCancelledBy() === 'client');
    }

    public function testPlaceTakenWhileClientEntersCode(): void
    {
        $c = $this->studio();
        $at = $this->at('10:00');
        $key = (new SlotView($at, \App\Enum\Format::Individual, 1))->key();
        $this->web->request('GET', "/c/{$c->getCode()}/book?at=$key");
        $this->web->submitForm('Получить код', ['first_name' => 'А', 'last_name' => 'Б', 'phone' => '+79993334455', 'consent' => '1']);
        static::getContainer()->get(BookingService::class)->book($this->em()->find($c::class, $c->getId()), $this->person(), $at, 'В', 'Г');
        $this->code('Подтвердить запись');
        self::assertSelectorTextContains('.alert-danger', 'мест');
        self::assertSelectorTextContains('h1', 'Студия');
        self::assertSame(1, $this->em()->getRepository(Booking::class)->count([]));
    }

    public function testClientSeesBothAdministratorsAndCannotTouchForeignBooking(): void
    {
        $service = static::getContainer()->get(BookingService::class);
        $me = $this->person();
        $service->book($this->studio(), $me, $this->at('10:00'), 'А', 'Б');
        $service->book($this->studio(), $me, $this->at('11:00'), 'А', 'Б');
        $foreign = $service->book($c = $this->studio(), $this->person(), $this->at('10:00'), 'Ч', 'Ж');
        $this->web->loginUser($me);
        $this->web->request('GET', '/my');
        self::assertSelectorCount(2, '.item');
        $token = $this->web->getCrawler()->filter('input[name=_token]')->attr('value');
        foreach (['cancel', 'move'] as $action) {
            $this->web->request('POST', "/my/{$foreign->getId()}/$action", ['_token' => $token]);
            self::assertResponseStatusCodeSame(404);
        }
        $this->web->request('GET', "/my/{$foreign->getId()}/event.ics");
        self::assertResponseStatusCodeSame(404);
        $this->web->request('GET', '/admin/bookings');
        self::assertResponseStatusCodeSame(403);
        // Администратор другого календаря тоже не может отменить чужую запись
        $this->web->loginUser($this->studio()->getOwner());
        $this->web->request('GET', '/admin/bookings/new');
        $token = $this->web->getCrawler()->filter('input[name=_token]')->attr('value');
        $this->web->request('POST', "/admin/bookings/{$foreign->getId()}/cancel", ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($this->em()->getRepository(Booking::class)->find($foreign->getId())->isActive());
    }

    public function testClientMovesBookingAndDownloadsEvent(): void
    {
        $b = static::getContainer()->get(BookingService::class)->book($this->studio(), $me = $this->person(), $this->at('10:00'), 'А', 'Б');
        $this->web->loginUser($me);
        $page = $this->web->request('GET', "/my/{$b->getId()}/move?date=".$this->at('10:00')->format('Y-m-d'));
        self::assertSelectorTextContains('.slot.no', 'ваша запись сейчас');
        self::assertSelectorCount(3, 'button.slot');
        $this->web->submit($page->filter('button.slot')->last()->form());
        self::assertSelectorTextContains('.alert-success', 'перенесена');
        self::assertSelectorTextContains('.item', '19:00-20:00');
        $this->web->request('GET', "/my/{$b->getId()}/event.ics");
        self::assertStringContainsString('DTSTART:'.$this->at('19:00')->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'), $this->web->getResponse()->getContent());
    }

    public function testAdministratorPages(): void
    {
        $c = $this->studio();
        static::getContainer()->get(BookingService::class)->book($c, $this->person(), $this->at('18:00'), '=1+1', 'Формула');
        $this->web->loginUser($c->getOwner());
        foreach (['/admin/bookings', '/admin/bookings?view=past', '/admin/bookings/new', '/admin/schedule', '/admin/integration', '/admin/crm'] as $url) {
            $this->web->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        $this->web->request('GET', '/admin/bookings.csv');
        self::assertStringContainsString("'=1+1", $this->web->getResponse()->getContent());
        $this->web->request('GET', '/admin/bookings/new?date='.$this->at('10:00')->format('Y-m-d'));
        $key = $this->web->getCrawler()->filter('input[name=at]')->first()->attr('value');
        $this->web->submitForm('Записать', ['at' => $key, 'first_name' => 'Звонок', 'last_name' => 'Телефонный', 'phone' => '9995556677']);
        self::assertSelectorTextContains('.alert-success', 'Клиент записан');
        self::assertSelectorTextContains('main', 'Звонок Телефонный');
    }

    public function testRequestWithoutTokenIsRejected(): void
    {
        $this->web->request('POST', '/login', ['phone' => '+79990000000']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testCodeStopsWorkingAfterFiveAttempts(): void
    {
        $otp = static::getContainer()->get(OtpService::class);
        $otp->issue('+79990000000');
        $errors = [];
        foreach (['1', '2', '3', '4', '5', '0000'] as $code) {
            try {
                $otp->verify('+79990000000', $code);
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }
        self::assertCount(6, $errors, 'верный код после пяти ошибок уже не принимается');
        self::assertStringContainsString('Запросите новый', $errors[5]);
    }
}
