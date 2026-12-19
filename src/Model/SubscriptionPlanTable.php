<?php

declare(strict_types=1);

namespace CodeIT\Payment\Model;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Subscription\SubscriptionInterface;

/**
 * A plan users subscribe to: a price per month or per year.
 *
 * Properties are filled from the database row, so they hold strings.
 */
class SubscriptionPlanTable extends AppTable implements SubscriptionInterface
{
    public const PERIOD_MONTH = 'month';
    public const PERIOD_YEAR = 'year';

    public $typeId;
    public $price;
    public $period;

    protected $goodFields = ['id', 'typeId', 'price', 'period'];

    public function __construct($id = null)
    {
        parent::__construct('subscriptionPlan', $id);
    }

    public function getAllPlans(): iterable
    {
        return $this->find([]);
    }

    public function getPrice(): float
    {
        $this->assertSelected();

        return (float) $this->price;
    }

    public function getPeriod(): string
    {
        $this->assertSelected();

        return (string) $this->period;
    }

    /**
     * Timestamp one plan period after $from.
     *
     * @throws \UnexpectedValueException for a period other than month or year
     */
    public function addPeriodTo(int $from): int
    {
        return match ($this->getPeriod()) {
            self::PERIOD_MONTH => strtotime('+1 month', $from),
            self::PERIOD_YEAR => strtotime('+1 year', $from),
            default => throw new \UnexpectedValueException('Bad payment plan period: ' . $this->period),
        };
    }

    private function assertSelected(): void
    {
        if (!$this->id) {
            throw new \LogicException('Plan is not selected');
        }
    }
}
