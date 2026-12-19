<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

/**
 * Base gateway error. Subclasses set DEFAULT_MESSAGE, translated through gettext
 * when no message is given.
 */
class GatewayException extends \RuntimeException implements ExceptionInterface
{
    protected const DEFAULT_MESSAGE = 'Payment gateway error';

    public function __construct(?string $message = null, ?\Throwable $previous = null)
    {
        parent::__construct($message ?? _(static::DEFAULT_MESSAGE), 0, $previous);
    }
}
