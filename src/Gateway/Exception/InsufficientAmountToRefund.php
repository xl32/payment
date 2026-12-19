<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class InsufficientAmountToRefund extends GatewayException
{
    public function __construct(float $asked, ?float $left = null, ?string $message = null)
    {
        parent::__construct($message ?? sprintf(
            _('Insufficient amount to refund: %.2f asked, %.2f left'),
            $asked,
            $left ?? 0.0
        ));
    }
}
