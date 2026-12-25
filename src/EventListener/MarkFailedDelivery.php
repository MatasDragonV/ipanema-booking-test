<?php

namespace App\EventListener;

use App\Entity\WebhookDelivery;
use App\Message\DeliverWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Uid\Uuid;

/** Когда попытки исчерпаны, журнал показывает «не доставлен», и администратор может отправить событие снова. */
#[AsEventListener(priority: -200)]
class MarkFailedDelivery
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$message instanceof DeliverWebhook) {
            return;
        }
        $this->em->find(WebhookDelivery::class, Uuid::fromString($message->deliveryId))?->giveUp();
        $this->em->flush();
    }
}
