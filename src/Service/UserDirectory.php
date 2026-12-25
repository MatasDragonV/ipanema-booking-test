<?php

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

class UserDirectory
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(string $phone): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['phone' => $phone]);
    }

    /** Имя существующего пользователя не меняется: запись хранит свои имя и фамилию. */
    public function findOrCreate(string $phone, string $firstName, string $lastName, bool $consent): User
    {
        $now = new \DateTimeImmutable();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO users (phone, first_name, last_name, consent_at, created_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (phone) DO NOTHING',
            [$phone, $firstName, $lastName, $consent ? $now : null, $now],
            [3 => Types::DATETIMETZ_IMMUTABLE, 4 => Types::DATETIMETZ_IMMUTABLE],
        );
        $user = $this->find($phone);
        if ($consent) {
            $user->giveConsent();
            $this->em->flush();
        }

        return $user;
    }
}
