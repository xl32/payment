<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Exception;

class CouponCodeLimitExceeded extends CouponException
{
    protected const DEFAULT_MESSAGE = 'Coupon code usage limit exceeded';
}
