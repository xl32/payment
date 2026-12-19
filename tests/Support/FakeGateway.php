<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Support;

use CodeIT\Payment\Gateway\Exception\TransactionDeclined;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Model\TransactionTable;

/** In-memory gateway: approves, declines or leaves invoices pending, and records refunds. */
final class FakeGateway implements GatewayInterface
{
    public const APPROVE = 'approve';
    public const DECLINE = 'decline';
    public const PENDING = 'pending';

    /** @var list<int> */
    public array $paid = [];
    /** @var list<array{int, float}> */
    public array $refunded = [];

    public function __construct(public string $mode = self::APPROVE)
    {
    }

    public function pay(InvoiceTable $invoice): void
    {
        if ($this->mode === self::DECLINE) {
            throw new TransactionDeclined('Card declined');
        }

        $this->paid[] = (int) $invoice->getId();
        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => 'AuthorizeNet',
            'txnNumber' => 'T' . $invoice->getId(),
            'type' => TransactionTable::TYPE_COMPLETED,
            'amount' => $invoice->amount,
        ]);
        if ($this->mode === self::PENDING) {
            $invoice->set(['status' => InvoiceTable::STATUS_PENDING]);
        } else {
            $invoice->markPaid('1111');
        }
    }

    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        $invoice->assertRefundable($refundAmount);
        $this->refunded[] = [(int) $invoice->getId(), $refundAmount];
        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => 'AuthorizeNet',
            'txnNumber' => 'R' . $invoice->getId(),
            'type' => TransactionTable::TYPE_REFUNDED,
            'amount' => -$refundAmount,
        ]);
        $invoice->recalcRefund();
    }
}
