<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Выходной или отпуск: даты включительно, строками Y-m-d по часам календаря. */
#[ORM\Entity]
#[ORM\Table(name: 'closed_periods')]
class ClosedPeriod
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Calendar::class, inversedBy: 'closedPeriods'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Calendar $calendar,
        #[ORM\Column(length: 10)]
        private string $dateFrom,
        #[ORM\Column(length: 10)]
        private string $dateTo,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $reason = null,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getDateFrom(): string { return $this->dateFrom; }
    public function getDateTo(): string { return $this->dateTo; }
    public function getReason(): ?string { return $this->reason; }

    public function covers(string $date): bool
    {
        return $date >= $this->dateFrom && $date <= $this->dateTo;
    }
}
