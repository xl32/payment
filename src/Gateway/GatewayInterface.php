<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway;

use CodeIT\Payment\Invoice\Model\InvoiceTable;

/**
 * A way to take money for an invoice.
 *
 * pay() charges the invoice, records the transaction and marks the invoice paid, or
 * pending when the gateway confirms asynchronously. It does not touch the
 * subscription: Subscription does that from the invoice status.
 */
interface GatewayInterface
{
    /**
     * @throws Exception\ExceptionInterface when the charge fails
     */
    public function pay(InvoiceTable $invoice): void;

    /**
     * Returns money for an invoice and records the refund.
     *
     * @throws Exception\ExceptionInterface
     */
    public function refund(InvoiceTable $invoice, float $refundAmount): void;
}
