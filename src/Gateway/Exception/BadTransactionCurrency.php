<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class BadTransactionCurrency extends GatewayException
{
    public function __construct(string $received, string $expected)
    {
        parent::__construct(sprintf(
            _('Unexpected transaction currency: received "%s" instead of "%s"'),
            $received,
            $expected
        ));
    }
}
