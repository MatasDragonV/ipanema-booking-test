<?php

namespace App\Service;

use App\Exception\BookingException;

/** Проверка простых полей форм. */
final class Input
{
    public static function required(?string $value, string $label, int $max = 100): string
    {
        return self::optional($value, $label, $max) ?? throw new BookingException("Заполните поле «{$label}».");
    }

    public static function optional(?string $value, string $label, int $max = 100): ?string
    {
        $value = trim(preg_replace('/[\p{C}\s]+/u', ' ', (string) $value) ?? '');
        if (mb_strlen($value) > $max) {
            throw new BookingException("Поле «{$label}» длиннее {$max} символов.");
        }

        return '' === $value ? null : $value;
    }
}
