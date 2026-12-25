<?php

namespace App\Service;

use App\Entity\Booking;
use App\Enum\Format;

/** Слот не хранится в базе: он вычисляется из расписания и числа активных записей. */
final readonly class SlotView
{
    public function __construct(
        /** В часовом поясе календаря */
        public \DateTimeImmutable $startsAt,
        public Format $format,
        public int $capacity,
        public ?string $title = null,
        public int $taken = 0,
        /** Время прошло или пересекается с записью, сделанной по прежнему расписанию */
        public bool $blocked = false,
    ) {
    }

    public function endsAt(): \DateTimeImmutable { return $this->startsAt->modify('+'.Booking::MINUTES.' minutes'); }
    public function free(): int { return $this->blocked ? 0 : max(0, $this->capacity - $this->taken); }
    public function isBookable(): bool { return $this->free() > 0; }

    /** Однозначное обозначение момента для ссылок и форм */
    public function key(): string { return $this->startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THi\Z'); }

    public static function parseKey(string $key): ?\DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat('!Ymd\THi\Z', $key, new \DateTimeZone('UTC'));

        return $at && $at->format('Ymd\THi\Z') === $key ? $at : null;
    }

    public function occupied(int $taken, bool $blocked): self
    {
        return new self($this->startsAt, $this->format, $this->capacity, $this->title, $taken, $blocked);
    }
}
