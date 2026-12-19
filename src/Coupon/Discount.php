<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon;

use CodeIT\Payment\Coupon\Model\CouponPriceTable;
use CodeIT\Payment\Model\SubscriptionPlanTable;

/**
 * Price of a plan with an optional coupon, and the text shown to users for it.
 *
 *     (new Discount())->setSubscriptionPlan($plan)->setCoupon($coupon)->getPriceText();
 *     // "$5.00 for three months, then $10.00/month"
 */
class Discount
{
    private const PERIOD_WORDS = [
        1 => 'first', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six',
        7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten', 11 => 'eleven', 12 => 'twelve',
    ];

    private ?CouponInterface $coupon = null;
    private ?SubscriptionPlanTable $subscriptionPlan = null;

    public function setCoupon(?CouponInterface $coupon): static
    {
        $this->coupon = $coupon;

        return $this;
    }

    public function setSubscriptionPlan(SubscriptionPlanTable $subscriptionPlan): static
    {
        $this->subscriptionPlan = $subscriptionPlan;

        return $this;
    }

    /**
     * Price of the Nth period (1-based), never negative.
     *
     * @throws \LogicException without a plan
     */
    public function getPriceForPeriod(int $periodNumber): float
    {
        $price = $this->plan()->getPrice();
        $discount = $this->discount();
        if ($discount === null || $discount['periods'] < $periodNumber) {
            return $price;
        }

        if ($discount['discountType'] === CouponPriceTable::TYPE_PERCENT) {
            return max(0.0, round($price * (1 - $discount['discount'] / 100), 2));
        }

        return max(0.0, $discount['discount']);
    }

    /** "$5.00 for three months, then $10.00/month", "Free for first year, then $110.00/year". */
    public function getPriceText(): string
    {
        $plan = $this->plan();
        $price = $this->getPriceForPeriod(1);
        $discount = $this->discount();
        if ($discount === null || $price === $plan->getPrice()) {
            return $this->money($plan->getPrice()) . '/' . $plan->getPeriod();
        }

        $periods = $this->periodWord($discount['periods']) . ' ' . $plan->getPeriod()
            . ($discount['periods'] > 1 ? 's' : '');
        $normal = $plan->getPrice() > 0 ? $this->money($plan->getPrice()) . '/' . $plan->getPeriod() : 'Free';

        return ($price > 0 ? $this->money($price) : 'Free') . ' for ' . $periods . ', then ' . $normal;
    }

    /** "$5.00 a Month For The First Six Months", "Free For The First Year". */
    public function getPriceTextShort(): string
    {
        $plan = $this->plan();
        $price = $this->getPriceForPeriod(1);
        $discount = $this->discount();
        if ($discount === null || $price === $plan->getPrice()) {
            return $this->money($plan->getPrice()) . '/' . $plan->getPeriod();
        }

        $text = $price > 0 ? $this->money($price) : 'Free';
        if ($price > 0 && $discount['periods'] > 1) {
            $text .= ' a ' . ucfirst($plan->getPeriod());
        }

        $periods = ucwords($this->periodWord($discount['periods']) . ' ' . $plan->getPeriod());
        if ($discount['periods'] > 1) {
            $periods = 'First ' . $periods . 's';
        }

        return $text . ' For The ' . $periods;
    }

    private function plan(): SubscriptionPlanTable
    {
        return $this->subscriptionPlan ?? throw new \LogicException('No subscription plan specified');
    }

    /** @return array{periods: int, discount: float, discountType: string}|null */
    private function discount(): ?array
    {
        return $this->coupon?->getDiscount((int) $this->plan()->id);
    }

    private function periodWord(int $periods): string
    {
        return self::PERIOD_WORDS[$periods] ?? (string) $periods;
    }

    private function money(float $amount): string
    {
        return '$' . number_format($amount, 2, '.', '');
    }
}
