<?php

namespace App\Service;

use App\Exception\BookingException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/** 8 905…, +7 905… и 905… это один и тот же номер в формате E.164. Без кода страны номер считается российским. */
class PhoneNormalizer
{
    public function normalize(string $input): string
    {
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse($input, 'RU');
        } catch (NumberParseException) {
            throw new BookingException('Проверьте номер телефона.');
        }
        if (!$util->isValidNumber($number)) {
            throw new BookingException('Проверьте номер телефона.');
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    public function pretty(string $e164): string
    {
        $util = PhoneNumberUtil::getInstance();
        try {
            return $util->format($util->parse($e164), PhoneNumberFormat::INTERNATIONAL);
        } catch (NumberParseException) {
            return $e164;
        }
    }
}
