<?php

namespace App\Entity;

use App\Enum\BookingStatus;
use App\Service\SlotView;
use App\Enum\Format;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: \App\Repository\BookingRepository::class)]
#[ORM\Table(name: 'bookings')]
#[ORM\Index(name: 'idx_bookings_calendar_time', columns: ['calendar_id', 'starts_at'])]
#[ORM\Index(name: 'idx_bookings_client', columns: ['client_id', 'starts_at'])]
#[ORM\UniqueConstraint(name: 'uniq_active_booking', columns: ['calendar_id', 'starts_at', 'client_id'], options: ['where' => "((status)::text = 'active'::text)"])]
class Booking
{
    public const MINUTES = 60;

    #[ORM\Id, ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;
    #[ORM\Column(length: 16, enumType: Format::class)]
    private Format $format;
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $title;
    #[ORM\Column(length: 16, enumType: BookingStatus::class)]
    private BookingStatus $status = BookingStatus::Active;
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;
    /** client | admin */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $cancelledBy = null;

    /** Имя и формат фиксируются на момент записи: расписание и профиль потом могут измениться. */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Calendar::class), ORM\JoinColumn(nullable: false)]
        private Calendar $calendar,
        #[ORM\ManyToOne(targetEntity: User::class), ORM\JoinColumn(nullable: false)]
        private User $client,
        SlotView $slot,
        #[ORM\Column(length: 100)]
        private string $firstName,
        #[ORM\Column(length: 100)]
        private string $lastName,
    ) {
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
        $this->moveTo($slot);
    }

    public function moveTo(SlotView $slot): void
    {
        $this->startsAt = $slot->startsAt->setTimezone(new \DateTimeZone('UTC'));
        $this->format = $slot->format;
        $this->title = $slot->title;
    }

    public function cancel(string $by): void
    {
        $this->status = BookingStatus::Cancelled;
        $this->cancelledAt = new \DateTimeImmutable();
        $this->cancelledBy = $by;
    }

    public function getId(): Uuid { return $this->id; }
    public function getCalendar(): Calendar { return $this->calendar; }
    public function getClient(): User { return $this->client; }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->startsAt->modify('+'.self::MINUTES.' minutes'); }
    public function getFormat(): Format { return $this->format; }
    public function getTitle(): ?string { return $this->title; }
    public function getFirstName(): string { return $this->firstName; }
    public function getLastName(): string { return $this->lastName; }
    public function getFullName(): string { return $this->firstName.' '.$this->lastName; }
    public function getStatus(): BookingStatus { return $this->status; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getCancelledBy(): ?string { return $this->cancelledBy; }
    public function isActive(): bool { return BookingStatus::Active === $this->status; }
    public function isEditable(): bool { return $this->isActive() && $this->startsAt > new \DateTimeImmutable(); }
}
