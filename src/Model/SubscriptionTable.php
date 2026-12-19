<?php

declare(strict_types=1);

namespace CodeIT\Payment\Model;

use CodeIT\Model\AppTable;

/**
 * One user's subscription. Timestamps are Unix seconds.
 *
 * status: new (created, nothing paid yet), ok, overdue (a payment failed),
 * cancelled (stops at paidUntil), suspended.
 */
class SubscriptionTable extends AppTable
{
    public const STATUS_NEW = 'new';
    public const STATUS_OK = 'ok';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_SUSPENDED = 'suspended';

    public $userId;
    public $start;
    public $couponId;
    public $paidUntil;
    public $invoicedUntil;
    public $plan;
    public $amount;
    public $price;
    /** Number of the current period, 1 for the first one. */
    public $period;
    public $status;
    public $couponChanged;

    protected $goodFields = [
        'id',
        'userId',
        'start',
        'couponId',
        'paidUntil',
        'invoicedUntil',
        'plan',
        'amount',
        'price',
        'period',
        'status',
        'couponChanged',
    ];

    public function __construct($id = null)
    {
        parent::__construct('subscription', $id);
    }

    /** Opens the next period: bumps the period number and invoicedUntil by one plan period. */
    public function nextPeriod(): void
    {
        $lock = 'subscription' . $this->id;
        $this->getLock($lock);
        try {
            $subscription = $this->get($this->id);
            $plan = new SubscriptionPlanTable($subscription->plan);
            $this->set([
                'period' => (int) $subscription->period + 1,
                'invoicedUntil' => $plan->addPeriodTo((int) $subscription->invoicedUntil),
            ]);
        } finally {
            $this->releaseLock($lock);
        }
    }
}
