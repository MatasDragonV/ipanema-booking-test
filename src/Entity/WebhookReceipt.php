<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Сторона «внешней системы»: что она получила. Повторы отсекаются по event_id. */
#[ORM\Entity]
#[ORM\Table(name: 'webhook_receipts')]
#[ORM\Index(name: 'idx_receipts_calendar', columns: ['calendar_code', 'received_at'])]
class WebhookReceipt
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 36)]
        private string $eventId,
        #[ORM\Column(length: 16)]
        private string $calendarCode,
        #[ORM\Column(length: 40)]
        private string $event,
        #[ORM\Column(type: Types::TEXT)]
        private string $body,
    ) {
        $this->receivedAt = new \DateTimeImmutable();
    }

    public function getEventId(): string { return $this->eventId; }
    public function getEvent(): string { return $this->event; }
    public function getBody(): string { return $this->body; }
    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }
    public function getData(): array { return json_decode($this->body, true) ?? []; }
}
