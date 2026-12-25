<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

/** Один человек = один телефон. Администратором его делает наличие календаря. */
#[ORM\Entity]
#[ORM\Table(name: 'users')]
class User implements UserInterface
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: Calendar::class, mappedBy: 'owner')]
    private ?Calendar $calendar = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 20, unique: true)]
        private string $phone,
        #[ORM\Column(length: 100)]
        private string $firstName,
        #[ORM\Column(length: 100)]
        private string $lastName,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $consentAt = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getPhone(): string { return $this->phone; }
    public function getFirstName(): string { return $this->firstName; }
    public function getLastName(): string { return $this->lastName; }
    public function getFullName(): string { return $this->firstName.' '.$this->lastName; }
    public function getCalendar(): ?Calendar { return $this->calendar; }
    public function setCalendar(Calendar $calendar): void { $this->calendar = $calendar; }

    public function giveConsent(): void { $this->consentAt ??= new \DateTimeImmutable(); }

    public function getRoles(): array
    {
        return $this->calendar ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    public function getUserIdentifier(): string { return $this->phone; }

    #[\Deprecated]
    public function eraseCredentials(): void {}
}
