<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class InvoiceNotFound extends GatewayException
{
    public function __construct(?int $invoiceId = null)
    {
        parent::__construct(sprintf(_('Invoice not found: received "%d"'), $invoiceId ?? 0));
    }
}
