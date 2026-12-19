<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\PayPal\Exception;

use CodeIT\Payment\Gateway\Exception\GatewayException;

/** PayPal did not confirm the IPN message: it did not come from PayPal or was altered. */
class IPNVerificationError extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'IPN verification error';
}
