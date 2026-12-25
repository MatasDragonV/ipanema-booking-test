<?php

namespace App\Service;

use App\Entity\Booking;
use App\Entity\Calendar;
use App\Entity\WebhookDelivery;
use App\Message\DeliverWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Transactional outbox: событие и сообщение в очереди пишутся той же транзакцией, что и запись.
 * Либо сохранилось все, либо ничего. HTTP-запрос делает worker.
 */
class WebhookPublisher
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus)
    {
    }

    public function booking(string $event, Booking $booking, ?\DateTimeImmutable $previousStart = null): void
    {
        $tz = $booking->getCalendar()->getTimezone();
        $data = ['booking' => [
            'id' => $booking->getId()->toRfc4122(),
            'starts_at' => $booking->getStartsAt()->setTimezone($tz)->format(\DATE_ATOM),
            'duration_minutes' => Booking::MINUTES,
            'format' => $booking->getFormat()->value,
            'title' => $booking->getTitle(),
            'status' => $booking->getStatus()->value,
        ]];
        if ($previousStart) {
            $data['booking']['previous_starts_at'] = $previousStart->setTimezone($tz)->format(\DATE_ATOM);
        }
        if ($booking->getCancelledBy()) {
            $data['booking']['cancelled_by'] = $booking->getCancelledBy();
        }
        $data['client'] = [
            'first_name' => $booking->getFirstName(),
            'last_name' => $booking->getLastName(),
            'phone' => $booking->getClient()->getPhone(),
        ];
        $this->publish($booking->getCalendar(), $event, $data);
    }

    public function test(Calendar $calendar): void
    {
        $this->em->wrapInTransaction(fn () => $this->publish($calendar, 'webhook.test', []));
    }

    public function resend(WebhookDelivery $delivery): void
    {
        $this->em->wrapInTransaction(function () use ($delivery) {
            $delivery->retry();
            $this->bus->dispatch(new DeliverWebhook($delivery->getId()->toRfc4122()));
        });
    }

    private function publish(Calendar $calendar, string $event, array $data): void
    {
        $id = Uuid::v7();
        $body = json_encode([
            'event_id' => $id->toRfc4122(),
            'event' => $event,
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'calendar' => ['code' => $calendar->getCode(), 'business_name' => $calendar->getTitle()],
        ] + $data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $this->em->persist(new WebhookDelivery($id, $calendar, $event, $body));
        $this->bus->dispatch(new DeliverWebhook($id->toRfc4122()));
    }
}
