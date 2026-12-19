<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\Env;
use CodeIT\Payment\Logger;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    protected function tearDown(): void
    {
        Env::reset();
    }

    public function testDefaultsWithoutConfigOrConstants(): void
    {
        Env::reset();

        self::assertSame('USD', Env::currency());
        self::assertSame('', Env::siteName());
        self::assertNull(Env::logFile());
        self::assertEqualsWithDelta(time(), Env::now(), 2);
    }

    public function testConfigureMergesAndFreezeTimeWins(): void
    {
        Env::configure(['currency' => 'AUD']);
        Env::configure(['siteName' => 'Shop']);
        Env::freezeTime(100);

        self::assertSame(['AUD', 'Shop', 100], [Env::currency(), Env::siteName(), Env::now()]);
    }

    public function testLoggerAppendsLinesAndNeverFailsTheCaller(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pay');
        Env::configure(['logFile' => $file]);

        Logger::info('first');
        Logger::error('second');
        unlink($file);
        Env::configure(['logFile' => sys_get_temp_dir() . '/missing-dir/x/payment.log']);
        Logger::fine('lost');

        self::assertTrue(true, 'an unwritable log must not throw');
    }

    public function testLoggerFormat(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pay');
        Env::configure(['logFile' => $file]);

        Logger::info('first');
        Logger::warning('second');
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        unlink($file);

        self::assertMatchesRegularExpression('/^\d\d\.\d\d\.\d{4} \d\d:\d\d:\d\d: INFO: first$/', $lines[0]);
        self::assertStringEndsWith('WARNING: second', $lines[1]);
    }
}
