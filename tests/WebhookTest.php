<?php

namespace App\Tests;

use App\Entity\WebhookDelivery;
use App\Enum\DeliveryStatus;
use App\Message\DeliverWebhook;
use App\MessageHandler\DeliverWebhookHandler;
use App\Service\BookingService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class WebhookTest extends WebTestCase
{
    use Fixtures;

    private function delivery(): WebhookDelivery
    {
        $c = $this->studio();
        static::getContainer()->get(BookingService::class)->book($c, $this->person(), $this->at('18:00'), 'Анна', 'Иванова');

        return $this->em()->getRepository(WebhookDelivery::class)->findOneBy([]);
    }

    public function testFailureIsLoggedThenRetrySucceeds(): void
    {
        self::createClient();
        $this->reset();
        $d = $this->delivery();
        $seen = [];
        $codes = [500, 200];
        $http = new MockHttpClient(function ($m, $url, $o) use (&$seen, &$codes) {
            $seen[] = $o;

            return new MockResponse('', ['http_code' => array_shift($codes)]);
        });
        $handler = new DeliverWebhookHandler($this->em(), $http, 'http://crm.test/hook');
        $msg = new DeliverWebhook($d->getId()->toRfc4122());
        try {
            $handler($msg);
            self::fail('Ошибка должна вернуть сообщение в очередь');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }
        self::assertSame(DeliveryStatus::Pending, $d->getStatus());
        $handler($msg);
        self::assertSame(DeliveryStatus::Delivered, $d->getStatus());
        self::assertSame(2, $d->getAttempts());
        self::assertSame($seen[0]['body'], $seen[1]['body'], 'event_id при повторе тот же');
        $handler($msg); // повторное сообщение ничего не отправляет
        self::assertCount(2, $seen);
        self::assertContains('X-Signature: sha256='.hash_hmac('sha256', $d->getBody(), $d->getCalendar()->getWebhookSecret()), $seen[0]['headers']);
    }

    public function testCustomUrlCannotReachPrivateNetwork(): void
    {
        self::createClient();
        $this->reset();
        $d = $this->delivery();
        $d->getCalendar()->setWebhookUrl('http://127.0.0.1:5432/');
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls) { ++$calls;

            return new MockResponse(''); });
        try {
            (new DeliverWebhookHandler($this->em(), $http, 'http://crm.test'))(new DeliverWebhook($d->getId()->toRfc4122()));
            self::fail('Запрос во внутреннюю сеть должен быть отклонен');
        } catch (\RuntimeException) {
            self::assertSame(0, $calls);
        }
    }

    public function testReceiverChecksSignatureAndDropsDuplicates(): void
    {
        $client = self::createClient();
        $this->reset();
        $d = $this->delivery();
        $sign = 'sha256='.hash_hmac('sha256', $d->getBody(), $d->getCalendar()->getWebhookSecret());
        $send = static function (string $signature) use ($client, $d) {
            $client->request('POST', '/demo/crm/webhook', server: ['HTTP_X_SIGNATURE' => $signature], content: $d->getBody());

            return [$client->getResponse()->getStatusCode(), json_decode($client->getResponse()->getContent(), true)['status'] ?? null];
        };
        $body = json_decode($d->getBody(), true);
        self::assertSame('booking.created', $body['event']);
        self::assertSame(['Анна', 'Иванова'], [$body['client']['first_name'], $body['client']['last_name']]);
        self::assertSame([401, null], $send('sha256=wrong'));
        self::assertSame([200, 'accepted'], $send($sign));
        self::assertSame([200, 'duplicate'], $send($sign));
    }
}
