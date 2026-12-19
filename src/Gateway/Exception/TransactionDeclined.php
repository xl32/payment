<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class TransactionDeclined extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Transaction declined';
}
