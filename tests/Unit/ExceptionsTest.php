<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\Coupon\Exception\CouponCodeExpired;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Gateway\PayPal\Exception\IPNVerificationError;
use PHPUnit\Framework\TestCase;

final class ExceptionsTest extends TestCase
{
    public function testEveryGatewayErrorIsCatchableAsOne(): void
    {
        foreach (
            [
            new Exception\AuthenticationFailed(),
            new Exception\BadCreditCardNumber(),
            new Exception\BadTransactionCurrency('EUR', 'USD'),
            new Exception\DuplicateTransaction(),
            new Exception\HTTPError(),
            new Exception\InsufficientAmountToRefund(1.0),
            new Exception\InvoiceNotFound(5),
            new Exception\NoCreditCardsFound(),
            new Exception\NotConfigured(),
            new Exception\NotImplemented(),
            new Exception\TransactionDeclined(),
            new IPNVerificationError(),
            ] as $exception
        ) {
            self::assertInstanceOf(Exception\ExceptionInterface::class, $exception);
            self::assertNotSame('', $exception->getMessage(), $exception::class);
        }
    }

    public function testMessages(): void
    {
        self::assertSame('No saved credit cards found', (new Exception\NoCreditCardsFound())->getMessage());
        self::assertSame('Custom', (new Exception\NoCreditCardsFound('Custom'))->getMessage());
        self::assertSame(
            'Insufficient amount to refund: 25.00 asked, 10.50 left',
            (new Exception\InsufficientAmountToRefund(25, 10.5))->getMessage()
        );
        self::assertSame(
            'Unexpected transaction currency: received "EUR" instead of "USD"',
            (new Exception\BadTransactionCurrency('EUR', 'USD'))->getMessage()
        );
        self::assertSame('Invoice not found: received "5"', (new Exception\InvoiceNotFound(5))->getMessage());
        self::assertSame('Coupon code expired', (new CouponCodeExpired())->getMessage());
    }

    public function testPreviousIsKept(): void
    {
        $previous = new \RuntimeException('cause');

        self::assertSame($previous, (new Exception\HTTPError(null, $previous))->getPrevious());
    }
}
