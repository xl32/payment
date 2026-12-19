<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class HTTPError extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Payment gateway did not respond';
}
