<?php

namespace App\Entity;

use App\Enum\DeliveryStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** Исходящее событие и журнал его доставки. id уходит получателю как event_id. */
#[ORM\Entity]
#[ORM\Table(name: 'webhook_deliveries')]
#[ORM\Index(name: 'idx_deliveries_calendar', columns: ['calendar_id', 'created_at'])]
class WebhookDelivery
{
    #[ORM\Column(length: 16, enumType: DeliveryStatus::class)]
    private DeliveryStatus $status = DeliveryStatus::Pending;
    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempts = 0;
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $responseCode = null;
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $lastError = null;
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    public function __construct(
        #[ORM\Id, ORM\Column(type: 'uuid')]
        private Uuid $id,
        #[ORM\ManyToOne(targetEntity: Calendar::class), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Calendar $calendar,
        #[ORM\Column(length: 40)]
        private string $event,
        #[ORM\Column(type: Types::TEXT)]
        private string $body,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function succeed(int $code): void
    {
        ++$this->attempts;
        $this->status = DeliveryStatus::Delivered;
        $this->responseCode = $code;
        $this->lastError = null;
        $this->deliveredAt = new \DateTimeImmutable();
    }

    public function attemptFailed(?int $code, string $error): void
    {
        ++$this->attempts;
        $this->responseCode = $code;
        $this->lastError = mb_substr($error, 0, 500);
    }

    public function giveUp(): void { $this->status = DeliveryStatus::Failed; }
    public function retry(): void { $this->status = DeliveryStatus::Pending; }

    public function getId(): Uuid { return $this->id; }
    public function getCalendar(): Calendar { return $this->calendar; }
    public function getEvent(): string { return $this->event; }
    public function getBody(): string { return $this->body; }
    public function getStatus(): DeliveryStatus { return $this->status; }
    public function getAttempts(): int { return $this->attempts; }
    public function getResponseCode(): ?int { return $this->responseCode; }
    public function getLastError(): ?string { return $this->lastError; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
