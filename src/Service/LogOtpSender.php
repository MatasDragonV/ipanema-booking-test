<?php

namespace App\Service;

use Psr\Log\LoggerInterface;

class LogOtpSender implements OtpSender
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function send(string $phone, string $code): void
    {
        $this->logger->info('Код подтверждения', ['phone' => $phone, 'code' => $code]);
    }
}
