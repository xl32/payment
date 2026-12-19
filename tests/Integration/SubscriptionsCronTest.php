<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Env;
use CodeIT\Payment\Subscription;
use CodeIT\Payment\Subscriptions;
use CodeIT\PaymentTest\Support\FakeGateway;

final class SubscriptionsCronTest extends DatabaseTestCase
{
    private function paidSubscription(FakeGateway $gateway): int
    {
        return (new Subscription())->forUser(3)->toPlan($this->plan(10.0))
            ->usingPaymentGateway($gateway)->create()->nextPeriod()->getSubscriptionId();
    }

    public function testNextPeriodsBillsOnlySubscriptionsWhosePeriodEnded(): void
    {
        $gateway = new FakeGateway();
        $id = $this->paidSubscription($gateway);
        $cron = (new Subscriptions())->setGateway($gateway);

        $cron->nextPeriods();
        self::assertCount(1, $gateway->paid, 'nothing is due yet');

        Env::freezeTime($this->plusMonth(self::NOW) + 1);
        $cron->nextPeriods();
        self::assertCount(2, $gateway->paid);
        self::assertSame(2, (int) $this->row('subscription', $id)['period']);
    }

    public function testNextPeriodsKeepsGoingAfterAFailure(): void
    {
        $gateway = new FakeGateway();
        $first = $this->paidSubscription($gateway);
        $second = $this->paidSubscription($gateway);

        Env::freezeTime($this->plusMonth(self::NOW) + 1);
        $gateway->mode = FakeGateway::DECLINE;
        (new Subscriptions())->setGateway($gateway)->nextPeriods();

        self::assertSame('overdue', $this->row('subscription', $first)['status']);
        self::assertSame('overdue', $this->row('subscription', $second)['status']);
    }

    public function testOverdueSubscriptionsAreCancelledAfterTwoWeeks(): void
    {
        $id = $this->paidSubscription(new FakeGateway());

        Env::freezeTime($this->plusMonth(self::NOW) + 13 * self::DAY);
        (new Subscriptions())->overdueSubscriptions();
        self::assertSame('ok', $this->row('subscription', $id)['status']);

        Env::freezeTime($this->plusMonth(self::NOW) + 15 * self::DAY);
        (new Subscriptions())->overdueSubscriptions();
        self::assertSame([], $this->row('subscription', $id), 'cancelled with no paid time left: deleted');
    }

    public function testCancelledSubscriptionsAreDeletedWhenPaidTimeEnds(): void
    {
        $id = $this->paidSubscription(new FakeGateway());
        (new Subscription())->setSubscriptionId($id)->cancel();

        (new Subscriptions())->cancelledSubscriptions();
        self::assertSame('cancelled', $this->row('subscription', $id)['status']);

        Env::freezeTime($this->plusMonth(self::NOW) + 1);
        (new Subscriptions())->cancelledSubscriptions();
        self::assertSame([], $this->row('subscription', $id));
    }

    public function testNextPeriodsNeedsAGateway(): void
    {
        $this->expectException(\LogicException::class);
        (new Subscriptions())->nextPeriods();
    }
}
