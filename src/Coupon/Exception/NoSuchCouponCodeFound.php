<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Exception;

class NoSuchCouponCodeFound extends CouponException
{
    protected const DEFAULT_MESSAGE = 'No such coupon code found';
}
