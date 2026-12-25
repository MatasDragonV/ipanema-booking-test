<?php

namespace App\Service;

/** Канал доставки кода. Для боевого режима достаточно реализовать отправку SMS. */
interface OtpSender
{
    public function send(string $phone, string $code): void;
}
