<?php

declare(strict_types=1);

namespace CodeIT\Payment;

use CodeIT\Payment\Gateway\Exception\BadCreditCardNumber;

/**
 * Card number helpers. Card numbers are never stored: use getMaskedNumber().
 */
final class BankCard
{
    private const TYPES = [
        'visa' => '/^4\d{12}(?:\d{3})?$/',
        'mastercard' => '/^(?:5[1-5]\d{2}|222[1-9]|22[3-9]\d|2[3-6]\d{2}|27[01]\d|2720)\d{12}$/',
        'amex' => '/^3[47]\d{13}$/',
        'diners' => '/^3(?:0[0-5]|[68]\d)\d{11}$/',
        'discover' => '/^6(?:011|5\d{2})\d{12}$/',
        'jcb' => '/^(?:2131|1800|35\d{3})\d{11}$/',
    ];

    /**
     * @throws BadCreditCardNumber when the number matches no known card type
     */
    public static function getType(string $cardNumber): string
    {
        $cardNumber = self::digits($cardNumber);
        foreach (self::TYPES as $type => $pattern) {
            if (preg_match($pattern, $cardNumber)) {
                return $type;
            }
        }

        throw new BadCreditCardNumber('Bad credit card number: Card type is unknown');
    }

    /** Luhn checksum; spaces and dashes are ignored, 12-19 digits are required. */
    public static function luhnCheck(string $cardNumber): bool
    {
        $digits = self::digits($cardNumber);
        $length = \strlen($digits);
        if ($length < 12 || $length > 19 || $digits !== preg_replace('/[\s-]/', '', $cardNumber)) {
            return false;
        }

        $sum = 0;
        foreach (str_split(strrev($digits)) as $position => $digit) {
            $digit = (int) $digit;
            if ($position % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }

    /** "4111111111111111" -> "************1111". */
    public static function getMaskedNumber(string $cardNumber): string
    {
        $cardNumber = self::digits($cardNumber);

        return str_repeat('*', max(0, \strlen($cardNumber) - 4)) . substr($cardNumber, -4);
    }

    /**
     * First second after the card expires (cards are valid through the end of the month).
     *
     * @param int|string $expireYear YYYY or YY
     * @throws BadCreditCardNumber
     */
    public static function getExpirationTime(int|string $expireMonth, int|string $expireYear): int
    {
        $month = (int) $expireMonth;
        $year = (int) $expireYear;
        if ($year < 100) {
            $year += 2000;
        }
        if ($year < 1970) {
            throw new BadCreditCardNumber('Bad credit card expiration year');
        }
        if ($month < 1 || $month > 12) {
            throw new BadCreditCardNumber('Bad credit card expiration month');
        }

        return gmmktime(0, 0, 0, $month + 1, 1, $year);
    }

    private static function digits(string $cardNumber): string
    {
        return preg_replace('/\D/', '', $cardNumber);
    }
}
