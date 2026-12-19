<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon;

/**
 * A coupon as Subscription and Discount use it. CouponTable is the stock
 * implementation; an application may supply its own.
 */
interface CouponInterface
{
    /**
     * Every discount of the coupon, keyed by plan id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDiscounts(?int $id = null): array;

    /**
     * Active discount for a plan, or null when the coupon gives none on it.
     *
     * @return array{periods: int, discount: float, discountType: string}|null
     */
    public function getDiscount(?int $planId = null, ?int $id = null): ?array;

    public function getId();

    /**
     * @throws Exception\NoSuchCouponCodeFound
     */
    public function setByName(string $couponCode);

    /** Called when a subscription starts using the coupon: counts one use. */
    public function used(?int $id = null): void;
}
