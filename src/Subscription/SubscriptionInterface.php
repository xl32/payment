<?php

declare(strict_types=1);

namespace CodeIT\Payment\Subscription;

/** A subscription plan: what one period costs and how long it is. */
interface SubscriptionInterface
{
    public function getPrice(): float;

    /** 'month' or 'year'. */
    public function getPeriod(): string;
}
