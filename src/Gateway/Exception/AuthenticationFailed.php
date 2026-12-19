<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class AuthenticationFailed extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Authentication on payment gateway failed';
}
