<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Model;

use CodeIT\Model\AppTable;

/**
 * Discount a coupon gives on one plan: for the first `periods` periods the price is
 * either reduced by `discount` percent (discountType 'percent') or set to `discount`
 * (discountType 'amount').
 */
class CouponPriceTable extends AppTable
{
    public const TYPE_PERCENT = 'percent';
    public const TYPE_AMOUNT = 'amount';

    public $couponId;
    public $planId;
    public $periods;
    public $discount;
    public $discountType;
    public $isActive;

    protected $goodFields = ['id', 'couponId', 'planId', 'periods', 'discount', 'discountType', 'isActive'];

    public function __construct($id = null)
    {
        parent::__construct('couponPrice', $id);
    }

    /**
     * @return array{periods: int, discount: float, discountType: string, planId: int}
     */
    public function getDiscount(): array
    {
        return [
            'periods' => (int) $this->periods,
            'discount' => (float) $this->discount,
            'discountType' => (string) $this->discountType,
            'planId' => (int) $this->planId,
        ];
    }

    /**
     * Every discount of a coupon, active or not, keyed by plan id.
     *
     * @return array<int, array{id: int, planId: int, isActive: bool, periods: int, discount: float,
     *     discountType: string}>
     */
    public function getDiscountsByCoupon(int $couponId): array
    {
        $discounts = [];
        foreach ($this->find([['couponId', '=', $couponId]]) as $row) {
            $discounts[(int) $row->planId] = [
                'id' => (int) $row->id,
                'planId' => (int) $row->planId,
                'isActive' => (bool) $row->isActive,
                'periods' => (int) $row->periods,
                'discount' => (float) $row->discount,
                'discountType' => (string) $row->discountType,
            ];
        }

        return $discounts;
    }

    /**
     * Active discount of a coupon for a plan, or null when the coupon gives none.
     *
     * @return array{periods: int, discount: float, discountType: string}|null
     */
    public function getDiscountByCoupon(int $couponId, ?int $planId = null): ?array
    {
        $row = $this->find([
            ['couponId', '=', $couponId],
            ['planId', $planId === null ? 'IS' : '=', $planId],
            ['isActive', '=', 1],
        ], 1)->current();

        return $row ? [
            'periods' => (int) $row->periods,
            'discount' => (float) $row->discount,
            'discountType' => (string) $row->discountType,
        ] : null;
    }
}
