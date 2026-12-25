<?php

namespace App\Entity;

use App\Enum\Format;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Рабочий интервал дня недели. Время хранится в минутах от полуночи по часам календаря. */
#[ORM\Entity]
#[ORM\Table(name: 'working_intervals')]
class WorkingInterval
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Calendar::class, inversedBy: 'intervals'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Calendar $calendar;

    /** 1 = понедельник, 7 = воскресенье */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $weekday;
    #[ORM\Column(type: Types::SMALLINT)]
    private int $startMinute;
    #[ORM\Column(type: Types::SMALLINT)]
    private int $endMinute;
    #[ORM\Column(length: 16, enumType: Format::class)]
    private Format $format;
    #[ORM\Column(type: Types::SMALLINT)]
    private int $capacity;
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $title;

    public function __construct(Calendar $calendar, int $weekday, int $startMinute, int $endMinute, Format $format = Format::Individual, int $capacity = 1, ?string $title = null)
    {
        $this->calendar = $calendar;
        $this->weekday = $weekday;
        $this->startMinute = $startMinute;
        $this->endMinute = $endMinute;
        $this->format = $format;
        $this->capacity = Format::Individual === $format ? 1 : $capacity;
        $this->title = $title;
    }

    public function getWeekday(): int { return $this->weekday; }
    public function getStartMinute(): int { return $this->startMinute; }
    public function getEndMinute(): int { return $this->endMinute; }
    public function getFormat(): Format { return $this->format; }
    public function getCapacity(): int { return $this->capacity; }
    public function getTitle(): ?string { return $this->title; }
}
