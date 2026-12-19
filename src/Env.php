<?php

declare(strict_types=1);

namespace CodeIT\Payment;

/**
 * Package-wide settings: currency, site name, log file and the clock.
 *
 * Values come from the 'Payment' config section (applied by the service factory),
 * then from the legacy constants PAYMENT_CURRENCY, SITE_NAME, BASEDIR and TIME,
 * then from defaults. Applications that defined those constants keep working
 * unchanged; Mezzio applications only need the config section.
 */
final class Env
{
    private static array $settings = [];
    private static ?int $frozenTime = null;

    /**
     * @param array{currency?: string, siteName?: string, logFile?: string|null} $settings
     */
    public static function configure(array $settings): void
    {
        self::$settings = $settings + self::$settings;
    }

    public static function reset(): void
    {
        self::$settings = [];
        self::$frozenTime = null;
    }

    /** Current Unix time; frozen in tests, TIME for legacy apps, time() otherwise. */
    public static function now(): int
    {
        return self::$frozenTime ?? (\defined('TIME') ? (int) \constant('TIME') : time());
    }

    public static function freezeTime(?int $timestamp): void
    {
        self::$frozenTime = $timestamp;
    }

    public static function currency(): string
    {
        return self::$settings['currency']
            ?? (\defined('PAYMENT_CURRENCY') ? (string) \constant('PAYMENT_CURRENCY') : 'USD');
    }

    public static function siteName(): string
    {
        return self::$settings['siteName'] ?? (\defined('SITE_NAME') ? (string) \constant('SITE_NAME') : '');
    }

    /** Payment log path, or null when logging is off. */
    public static function logFile(): ?string
    {
        if (\array_key_exists('logFile', self::$settings)) {
            return self::$settings['logFile'];
        }

        return \defined('BASEDIR') ? rtrim((string) \constant('BASEDIR'), '/') . '/.log/payment.log' : null;
    }
}
