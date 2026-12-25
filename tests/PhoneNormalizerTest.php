<?php

namespace App\Tests;

use App\Exception\BookingException;
use App\Service\PhoneNormalizer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerTest extends TestCase
{
    #[TestWith(['8 (905) 111-22-33', '+79051112233'])]
    #[TestWith(['+7 905 111 22 33', '+79051112233'])]
    #[TestWith(['9051112233', '+79051112233'])]
    #[TestWith(['+995 555 12 34 56', '+995555123456'])]
    public function testSameNumberInAnyForm(string $in, string $out): void
    {
        self::assertSame($out, (new PhoneNormalizer())->normalize($in));
    }

    #[TestWith(['12345'])]
    #[TestWith(['телефон'])]
    #[TestWith([''])]
    public function testRejectsGarbage(string $in): void
    {
        $this->expectException(BookingException::class);
        (new PhoneNormalizer())->normalize($in);
    }
}
