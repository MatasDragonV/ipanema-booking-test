<?php

namespace App\Twig;

use App\Service\PhoneNormalizer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AppExtension extends AbstractExtension
{
    public function __construct(private PhoneNormalizer $phones)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('phone', $this->phones->pretty(...)),
            // Шаблоны ICU: «d MMMM, EEEE»
            new TwigFilter('ru', static function (\DateTimeInterface|string $date, string $pattern, ?\DateTimeZone $tz = null): string {
                if (\is_string($date)) {
                    $date = new \DateTimeImmutable($date, $tz ??= new \DateTimeZone('UTC'));
                }

                return (new \IntlDateFormatter('ru_RU', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz ?? $date->getTimezone(), null, $pattern))->format($date);
            }),
            new TwigFilter('clock', static fn (int $m): string => \sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60)),
            new TwigFilter('tzname', static function (\DateTimeZone $tz): string {
                if ('Europe/Moscow' === $tz->getName()) {
                    return 'МСК';
                }

                return (new \IntlDateFormatter('ru_RU', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, null, 'VVV, O'))->format(new \DateTimeImmutable());
            }),
        ];
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('plural', static function (int $n, string $one, string $few, string $many): string {
            $m = $n % 100;
            $form = $m >= 11 && $m <= 14 ? $many : match ($n % 10) { 1 => $one, 2, 3, 4 => $few, default => $many };

            return $n.' '.$form;
        })];
    }
}
