<?php

namespace App\MessageHandler;

use App\Entity\WebhookDelivery;
use App\Enum\DeliveryStatus;
use App\Message\DeliverWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
class DeliverWebhookHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private HttpClientInterface $http,
        private string $defaultWebhookUrl,
    ) {
    }

    public function __invoke(DeliverWebhook $message): void
    {
        $delivery = $this->em->find(WebhookDelivery::class, Uuid::fromString($message->deliveryId));
        if (!$delivery || DeliveryStatus::Delivered === $delivery->getStatus()) {
            return;
        }
        $calendar = $delivery->getCalendar();
        // Адрес из формы задает пользователь: во внутреннюю сеть сервера по нему ходить нельзя (SSRF)
        $custom = $calendar->getWebhookUrl();
        $http = $custom ? new NoPrivateNetworkHttpClient($this->http) : $this->http;

        $code = null;
        try {
            $code = $http->request('POST', $custom ?? $this->defaultWebhookUrl, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Event-Id' => $delivery->getId()->toRfc4122(),
                    'X-Signature' => 'sha256='.hash_hmac('sha256', $delivery->getBody(), $calendar->getWebhookSecret()),
                ],
                'body' => $delivery->getBody(),
                'timeout' => 5,
                'max_redirects' => 0,
            ])->getStatusCode();
            $error = $code >= 200 && $code < 300 ? null : "Ответ $code";
        } catch (ExceptionInterface $e) {
            $error = $e->getMessage();
        }

        if (null === $error) {
            $delivery->succeed($code);
            $this->em->flush();

            return;
        }
        $delivery->attemptFailed($code, $error);
        $this->em->flush();
        // Исключение возвращает сообщение в очередь: повторы через 5, 20 и 80 секунд
        throw new \RuntimeException('Webhook не доставлен: '.$error);
    }
}
