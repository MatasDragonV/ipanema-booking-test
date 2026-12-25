<?php

namespace App\Service;

use App\Exception\BookingException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class OtpService
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private Connection $db,
        private OtpSender $sender,
        private string $otpTestCode,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    public function issue(string $phone): void
    {
        $code = '' !== $this->otpTestCode ? $this->otpTestCode : \sprintf('%04d', random_int(0, 9999));
        $this->db->executeStatement(
            'INSERT INTO otp_codes (phone, code_hash, expires_at, attempts) VALUES (:p, :h, :e, 0)
             ON CONFLICT (phone) DO UPDATE SET code_hash = EXCLUDED.code_hash, expires_at = EXCLUDED.expires_at, attempts = 0',
            ['p' => $phone, 'h' => $this->hash($phone, $code), 'e' => new \DateTimeImmutable('+10 minutes')],
            ['e' => Types::DATETIMETZ_IMMUTABLE],
        );
        $this->sender->send($phone, $code);
    }

    public function verify(string $phone, string $code): void
    {
        // Попытка списывается одним запросом до проверки, поэтому параллельным перебором лимит не обойти
        $hash = $this->db->fetchOne(
            'UPDATE otp_codes SET attempts = attempts + 1 WHERE phone = ? AND attempts < ? AND expires_at > now() RETURNING code_hash',
            [$phone, self::MAX_ATTEMPTS],
        );
        if (false === $hash) {
            throw new BookingException('Код больше не действует. Запросите новый.');
        }
        if (!hash_equals($hash, $this->hash($phone, trim($code)))) {
            throw new BookingException('Неверный код.');
        }
        $this->db->executeStatement('DELETE FROM otp_codes WHERE phone = ?', [$phone]);
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.':'.$code, $this->secret);
    }
}
