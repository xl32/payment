<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class NoCreditCardsFound extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'No saved credit cards found';
}
