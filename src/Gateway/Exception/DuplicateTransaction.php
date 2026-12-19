<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class DuplicateTransaction extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Duplicate Transaction';
}
