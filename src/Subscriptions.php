<?php

declare(strict_types=1);

namespace CodeIT\Payment;

use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Model\SubscriptionTable;

/**
 * Cron jobs over all subscriptions. Run them daily, in this order:
 *
 *     $subscriptions->nextPeriods();            // bill subscriptions whose period ended
 *     $subscriptions->overdueSubscriptions();   // cancel ones unpaid for two weeks
 *     $subscriptions->cancelledSubscriptions(); // delete cancelled ones past their paid time
 */
class Subscriptions
{
    public const OVERDUE_GRACE = '2 weeks ago';

    protected ?GatewayInterface $gateway = null;

    public function setGateway(GatewayInterface $gateway): static
    {
        $this->gateway = $gateway;

        return $this;
    }

    /** @deprecated 2.0.0 use setGateway() */
    public function setPayPalVault(GatewayInterface $payPalVault): static
    {
        return $this->setGateway($payPalVault);
    }

    /** Invoices and charges every active subscription whose invoiced period has ended. */
    public function nextPeriods(): void
    {
        $gateway = $this->gateway ?? throw new \LogicException('No payment gateway: call setGateway()');
        $due = [['status', '=', SubscriptionTable::STATUS_OK], ['invoicedUntil', '<', Env::now()]];
        foreach ($this->ids($due) as $id) {
            Logger::info(sprintf('Trying to prolong subscription %d', $id));
            try {
                (new Subscription())->setSubscriptionId($id)->usingPaymentGateway($gateway)->nextPeriod();
                Logger::fine(sprintf('Subscription %d: OK', $id));
            } catch (\Throwable $e) {
                Logger::error(sprintf('Subscription %d: ERROR: %s', $id, $e->getMessage()));
            }
        }
    }

    /** Cancels subscriptions not paid for more than OVERDUE_GRACE. */
    public function overdueSubscriptions(): void
    {
        $statuses = [SubscriptionTable::STATUS_NEW, SubscriptionTable::STATUS_OK, SubscriptionTable::STATUS_OVERDUE];
        $before = strtotime(self::OVERDUE_GRACE, Env::now());
        foreach ($this->ids([['status', 'IN', $statuses], ['paidUntil', '<', $before]]) as $id) {
            Logger::info(sprintf('Subscription %d was overdue: Cancelled', $id));
            (new Subscription())->setSubscriptionId($id)->cancel();
        }
    }

    /** Deletes cancelled subscriptions whose paid time is over. */
    public function cancelledSubscriptions(): void
    {
        $ended = [['status', '=', SubscriptionTable::STATUS_CANCELLED], ['paidUntil', '<', Env::now()]];
        foreach ($this->ids($ended) as $id) {
            Logger::info(sprintf('Subscription %d was cancelled: Deleted', $id));
            (new Subscription())->setSubscriptionId($id)->delete();
        }
    }

    /** @return list<int> */
    private function ids(array $where): array
    {
        $ids = [];
        foreach ((new SubscriptionTable())->findSimple($where, 0, 0, 'id') as $row) {
            $ids[] = (int) $row->id;
        }

        return $ids;
    }
}
