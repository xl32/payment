<?php

declare(strict_types=1);

namespace CodeIT\Payment;

/**
 * Append-only payment log (see Env::logFile()). Never logs card numbers: callers
 * pass masked numbers only.
 */
final class Logger
{
    public const LEVEL_ERROR = 'ERROR';
    public const LEVEL_WARN = 'WARNING';
    public const LEVEL_INFO = 'INFO';
    public const LEVEL_FINE = 'FINE';

    public static function log(string $message, string $level = self::LEVEL_FINE): void
    {
        $file = Env::logFile();
        if ($file === null) {
            return;
        }

        @file_put_contents($file, date('d.m.Y H:i:s: ') . $level . ': ' . $message . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function error(string $message): void
    {
        self::log($message, self::LEVEL_ERROR);
    }

    public static function warning(string $message): void
    {
        self::log($message, self::LEVEL_WARN);
    }

    public static function info(string $message): void
    {
        self::log($message, self::LEVEL_INFO);
    }

    public static function fine(string $message): void
    {
        self::log($message, self::LEVEL_FINE);
    }
}
