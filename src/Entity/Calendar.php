<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'calendars')]
class Calendar
{
    public const HORIZONS = [7, 14, 30, 60];

    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    /** Появляется при первом сохранении расписания и больше не меняется. */
    #[ORM\Column(length: 16, unique: true, nullable: true)]
    private ?string $code = null;

    #[ORM\Column(length: 64)]
    private string $timezone = 'Europe/Moscow';

    #[ORM\Column(type: Types::SMALLINT)]
    private int $horizonDays = 14;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $webhookUrl = null;

    #[ORM\Column(length: 64)]
    private string $webhookSecret;

    /** @var Collection<int, WorkingInterval> */
    #[ORM\OneToMany(targetEntity: WorkingInterval::class, mappedBy: 'calendar', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['weekday' => 'ASC', 'startMinute' => 'ASC'])]
    private Collection $intervals;

    /** @var Collection<int, ClosedPeriod> */
    #[ORM\OneToMany(targetEntity: ClosedPeriod::class, mappedBy: 'calendar', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['dateFrom' => 'ASC'])]
    private Collection $closedPeriods;

    public function __construct(
        #[ORM\OneToOne(targetEntity: User::class, inversedBy: 'calendar'), ORM\JoinColumn(nullable: false, unique: true)]
        private User $owner,
        #[ORM\Column(length: 150, nullable: true)]
        private ?string $businessName = null,
    ) {
        $owner->setCalendar($this);
        $this->intervals = new ArrayCollection();
        $this->closedPeriods = new ArrayCollection();
        $this->webhookSecret = bin2hex(random_bytes(24));
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getCode(): ?string { return $this->code; }
    public function getBusinessName(): ?string { return $this->businessName; }
    public function getTitle(): string { return $this->businessName ?: $this->owner->getFullName(); }
    public function getTimezone(): \DateTimeZone { return new \DateTimeZone($this->timezone); }
    public function getHorizonDays(): int { return $this->horizonDays; }
    public function getWebhookUrl(): ?string { return $this->webhookUrl; }
    public function getWebhookSecret(): string { return $this->webhookSecret; }
    /** @return Collection<int, WorkingInterval> */
    public function getIntervals(): Collection { return $this->intervals; }
    /** @return Collection<int, ClosedPeriod> */
    public function getClosedPeriods(): Collection { return $this->closedPeriods; }

    public function configure(?string $businessName, string $timezone, int $horizonDays): void
    {
        $this->businessName = $businessName;
        $this->timezone = $timezone;
        $this->horizonDays = $horizonDays;
    }

    public function setWebhookUrl(?string $url): void { $this->webhookUrl = $url; }

    public function publish(): void
    {
        if (null !== $this->code) {
            return;
        }
        // Без похожих символов (0/O, 1/l/I): ссылку удобно продиктовать
        $alphabet = '23456789abcdefghjkmnpqrstuvwxyz';
        $this->code = '';
        for ($i = 0; $i < 10; ++$i) {
            $this->code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
        }
    }

    public function isClosedOn(string $date): bool
    {
        return $this->closedPeriods->exists(static fn ($k, ClosedPeriod $p) => $p->covers($date));
    }
}
