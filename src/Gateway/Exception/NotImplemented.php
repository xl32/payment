<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class NotImplemented extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Method Not Implemented';
}
