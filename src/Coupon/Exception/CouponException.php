<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Exception;

class CouponException extends \RuntimeException
{
    protected const DEFAULT_MESSAGE = 'Coupon error';

    public function __construct(?string $message = null, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message ?? _(static::DEFAULT_MESSAGE), $code, $previous);
    }
}
