<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\BankCard;
use CodeIT\Payment\Gateway\Exception\BadCreditCardNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankCardTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cardTypes(): iterable
    {
        yield 'visa 16' => ['4111111111111111', 'visa'];
        yield 'visa 13' => ['4222222222222', 'visa'];
        yield 'mastercard 5-series' => ['5105105105105100', 'mastercard'];
        yield 'mastercard 2-series' => ['2223000048400011', 'mastercard'];
        yield 'amex' => ['378282246310005', 'amex'];
        yield 'diners' => ['30569309025904', 'diners'];
        yield 'discover' => ['6011111111111117', 'discover'];
        yield 'jcb' => ['3530111333300000', 'jcb'];
        yield 'with spaces' => ['4111 1111 1111 1111', 'visa'];
    }

    #[DataProvider('cardTypes')]
    public function testGetType(string $number, string $type): void
    {
        self::assertSame($type, BankCard::getType($number));
    }

    public function testUnknownTypeThrows(): void
    {
        $this->expectException(BadCreditCardNumber::class);
        $this->expectExceptionMessage('Card type is unknown');
        BankCard::getType('0111111111111111');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function luhnCases(): iterable
    {
        foreach (self::cardTypes() as $name => [$number]) {
            yield $name => [$number, true];
        }
        yield 'dashes' => ['4111-1111-1111-1111', true];
        yield 'wrong check digit' => ['4111111111111110', false];
        yield 'swapped digits' => ['5115105105105100', false];
        yield 'empty' => ['', false];
        yield 'zeros too short' => ['0000', false];
        yield 'letters' => ['4111a11111111111', false];
        yield 'twenty digits' => ['41111111111111111113', false];
    }

    #[DataProvider('luhnCases')]
    public function testLuhnCheck(string $number, bool $valid): void
    {
        self::assertSame($valid, BankCard::luhnCheck($number));
    }

    public function testGetMaskedNumber(): void
    {
        self::assertSame('************1111', BankCard::getMaskedNumber('4111111111111111'));
        self::assertSame('**********5904', BankCard::getMaskedNumber('3056 9309 0259 04'));
        self::assertSame('123', BankCard::getMaskedNumber('123'));
    }

    public function testExpirationIsTheStartOfTheNextMonth(): void
    {
        self::assertSame(gmmktime(0, 0, 0, 12, 1, 2017), BankCard::getExpirationTime(11, 2017));
        self::assertSame(gmmktime(0, 0, 0, 1, 1, 2023), BankCard::getExpirationTime('12', '22'));
        self::assertSame(gmmktime(0, 0, 0, 2, 1, 1990), BankCard::getExpirationTime(1, 1990));
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function badExpirations(): iterable
    {
        yield 'year before 1970' => [1, 1969, 'year'];
        yield 'month 0' => [0, 2030, 'month'];
        yield 'month 13' => [13, 2030, 'month'];
    }

    #[DataProvider('badExpirations')]
    public function testBadExpiration(int $month, int $year, string $what): void
    {
        $this->expectException(BadCreditCardNumber::class);
        $this->expectExceptionMessage("expiration $what");
        BankCard::getExpirationTime($month, $year);
    }
}
