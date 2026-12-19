<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

class BadCreditCardNumber extends GatewayException
{
    protected const DEFAULT_MESSAGE = 'Bad credit card number: did not pass Luhn check';
}
