<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Gateway\Exception\InsufficientAmountToRefund;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Model\TransactionTable;

final class InvoiceTest extends DatabaseTestCase
{
    private function paidInvoice(float $amount): InvoiceTable
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 1, 'amount' => $amount, 'status' => 'paid']);
        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => 'PayPal',
            'txnNumber' => 'T1',
            'amount' => $amount,
        ]);

        return $invoice;
    }

    private function refund(InvoiceTable $invoice, float $amount): void
    {
        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => 'PayPal',
            'txnNumber' => 'R' . $amount,
            'type' => 'Refunded',
            'amount' => -$amount,
        ]);
        $invoice->recalcRefund();
    }

    public function testCreateDefaultsTheCreationTime(): void
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 1, 'amount' => 5]);

        self::assertSame(self::NOW, (int) $invoice->created);
        self::assertSame('new', $invoice->status);
    }

    public function testCreateWithoutUserIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new InvoiceTable())->create(['amount' => 5]);
    }

    public function testPartialThenFullRefund(): void
    {
        $invoice = $this->paidInvoice(30.0);

        $this->refund($invoice, 10.0);
        self::assertSame(['partialRefund', 10.0, 20.0], [$invoice->status, (float) $invoice->refund, $invoice->refundableAmount()]);

        $this->refund($invoice, 20.0);
        self::assertSame(['fullRefund', 30.0, 0.0], [$invoice->status, (float) $invoice->refund, $invoice->refundableAmount()]);
    }

    public function testAssertRefundable(): void
    {
        $invoice = $this->paidInvoice(30.0);
        $invoice->assertRefundable(30.0);

        $this->expectException(InsufficientAmountToRefund::class);
        $invoice->assertRefundable(30.01);
    }

    public function testTransactionDefaultsAndCompletedLookup(): void
    {
        $invoice = $this->paidInvoice(30.0);
        $row = $this->rows('SELECT * FROM "transaction"')[0];

        self::assertSame([self::NOW, 'USD'], [(int) $row['created'], $row['currency']]);
        self::assertSame('T1', (new TransactionTable())->findCompletedTxnNumber((int) $invoice->getId()));
        self::assertNull((new TransactionTable())->findCompletedTxnNumber(999));
    }
}
