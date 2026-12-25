<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Последний код для номера. Хранится хеш, число попыток ограничено. */
#[ORM\Entity]
#[ORM\Table(name: 'otp_codes')]
class OtpCode
{
    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempts = 0;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 20)]
        private string $phone,
        #[ORM\Column(length: 255)]
        private string $codeHash,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
    ) {
    }
}
