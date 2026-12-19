<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Exception;

class CouponCodeExpired extends CouponException
{
    protected const DEFAULT_MESSAGE = 'Coupon code expired';
}
