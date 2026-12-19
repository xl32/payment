<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class NotConfigured extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Not Configured';
}
