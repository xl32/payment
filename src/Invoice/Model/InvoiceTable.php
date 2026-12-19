<?php

declare(strict_types=1);

namespace CodeIT\Payment\Invoice\Model;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception\InsufficientAmountToRefund;

/**
 * An amount a user owes, usually one subscription period.
 *
 * status: new, pending (sent to the gateway, waiting for its confirmation), fail,
 * paid, partialRefund, fullRefund. refund is the amount already returned.
 */
class InvoiceTable extends AppTable
{
    public const STATUS_NEW = 'new';
    public const STATUS_PENDING = 'pending';
    public const STATUS_FAIL = 'fail';
    public const STATUS_PAID = 'paid';
    public const STATUS_FULL_REFUND = 'fullRefund';
    public const STATUS_PARTIAL_REFUND = 'partialRefund';

    public $created;
    public $paid;
    public $status;
    public $amount;
    public $refund;
    public $subscription;
    public $period;
    public $paidWithCardLast4Digits;
    public $couponText;
    public $couponValue;
    public $userId;
    public $description;

    protected $goodFields = [
        'id',
        'created',
        'paid',
        'status',
        'amount',
        'refund',
        'subscription',
        'period',
        'paidWithCardLast4Digits',
        'couponText',
        'couponValue',
        'userId',
        'description',
    ];

    public function __construct($id = null)
    {
        parent::__construct('invoice', $id);
    }

    /**
     * Creates an invoice; 'created' defaults to now.
     *
     * @throws \InvalidArgumentException without a userId
     */
    public function create($params)
    {
        $params['created'] ??= Env::now();
        if (empty($params['userId'])) {
            throw new \InvalidArgumentException('UserId not set for new invoice');
        }

        return parent::create($params);
    }

    public function markPaid(?string $cardLast4Digits = null): void
    {
        $data = ['status' => self::STATUS_PAID, 'paid' => Env::now()];
        if ($cardLast4Digits !== null) {
            $data['paidWithCardLast4Digits'] = $cardLast4Digits;
        }
        $this->set($data);
    }

    public function refundableAmount(): float
    {
        return round((float) $this->amount - (float) $this->refund, 2);
    }

    /**
     * @throws InsufficientAmountToRefund when less than $amount is left to refund
     */
    public function assertRefundable(float $amount): void
    {
        if ($amount <= 0 || $this->refundableAmount() < round($amount, 2)) {
            throw new InsufficientAmountToRefund($amount, $this->refundableAmount());
        }
    }

    /**
     * Recomputes status and refund from the transaction table. Call it after a
     * refund transaction was recorded.
     */
    public function recalcRefund(): void
    {
        $lock = 'invoice' . $this->id;
        $this->getLock($lock);
        try {
            $paid = (float) $this->getCell(
                'SELECT COALESCE(SUM(amount), 0) FROM `transaction` WHERE invoiceId = ?',
                [$this->id]
            );
            $amount = (float) $this->amount;
            if ($paid > 0.004) {
                $this->set(['status' => self::STATUS_PARTIAL_REFUND, 'refund' => round($amount - $paid, 2)]);
            } else {
                $this->set(['status' => self::STATUS_FULL_REFUND, 'refund' => $amount]);
            }
        } finally {
            $this->releaseLock($lock);
        }
    }

    /** Amount still refundable on invoices of a subscription paid after $fromTime. */
    public function getMaxAmountForRefund(int $subscriptionId, int $fromTime): float
    {
        return (float) $this->getCell(
            'SELECT COALESCE(SUM(amount) - SUM(refund), 0) FROM invoice WHERE subscription = ? AND paid > ?',
            [$subscriptionId, $fromTime]
        );
    }
}
