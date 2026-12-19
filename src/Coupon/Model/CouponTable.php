<?php

declare(strict_types=1);

namespace CodeIT\Payment\Coupon\Model;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Coupon\CouponInterface;
use CodeIT\Payment\Coupon\Exception\NoSuchCouponCodeFound;

/**
 * A coupon code. `name` is the code users type; `times` limits how often it can be
 * used (empty for unlimited); `start`/`end` limit when.
 */
class CouponTable extends AppTable implements CouponInterface
{
    public $title;
    public $name;
    public $description;
    public $times;
    public $timesUsed;
    public $firstTimeOnly;
    public $start;
    public $end;

    public $startDay;
    public $startMonth;
    public $startYear;
    public $endDay;
    public $endMonth;
    public $endYear;

    private ?CouponPriceTable $priceTable = null;

    protected $goodFields = [
        'id',
        'title',
        'description',
        'times',
        'timesUsed',
        'name',
        'firstTimeOnly',
        'start',
        'end',
    ];

    public function __construct($id = null)
    {
        parent::__construct('coupon', $id);
    }

    public function setByName(string $couponCode)
    {
        $row = $this->select(['name' => $couponCode])->current();
        if (!$row) {
            throw new NoSuchCouponCodeFound();
        }

        return $this->setId($row['id']);
    }

    public function getDiscounts(?int $id = null): array
    {
        return $this->getPriceTable()->getDiscountsByCoupon($id ?? (int) $this->id);
    }

    public function getDiscount(?int $planId = null, ?int $id = null): ?array
    {
        return $this->getPriceTable()->getDiscountByCoupon($id ?? (int) $this->id, $planId);
    }

    /** Also fills the start/end day, month and year fields used by edit forms. */
    public function setId($id)
    {
        $item = parent::setId($id);
        foreach (['start', 'end'] as $field) {
            $time = $item->{$field} ? (int) $item->{$field} : null;
            $this->{$field . 'Day'} = $time ? date('d', $time) : null;
            $this->{$field . 'Month'} = $time ? date('m', $time) : null;
            $this->{$field . 'Year'} = $time ? date('Y', $time) : null;
        }

        return $item;
    }

    /**
     * Counts one use. Limits are enforced by Form\Validator\Coupon when the code is
     * entered, not here: a coupon already accepted is never refused at payment.
     */
    public function used(?int $id = null): void
    {
        $id ??= (int) $this->id;
        $lock = 'couponUse' . $id;
        $this->getLock($lock);
        try {
            $this->update(['timesUsed' => new \Laminas\Db\Sql\Expression('timesUsed + 1')], ['id' => $id]);
            if ($id === (int) $this->id) {
                $this->setId($id);
            }
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function setPriceTable(CouponPriceTable $priceTable): void
    {
        $this->priceTable = $priceTable;
    }

    private function getPriceTable(): CouponPriceTable
    {
        return $this->priceTable ??= new CouponPriceTable();
    }
}
