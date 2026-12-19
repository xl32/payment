<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception\InsufficientAmountToRefund;
use CodeIT\Payment\Gateway\Exception\TransactionDeclined;
use CodeIT\Payment\Subscription;
use CodeIT\PaymentTest\Support\FakeGateway;

final class SubscriptionTest extends DatabaseTestCase
{
    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakeGateway();
    }

    private function subscribe(int $planId, $coupon = null): Subscription
    {
        return (new Subscription())
            ->forUser(7)
            ->toPlan($planId)
            ->withCoupon($coupon)
            ->usingPaymentGateway($this->gateway)
            ->create();
    }

    public function testCreateStoresANewUnpaidSubscription(): void
    {
        $subscription = $this->subscribe($this->plan(10.0));
        $row = $this->row('subscription', $subscription->getSubscriptionId());

        self::assertSame('new', $row['status']);
        self::assertSame(0, (int) $row['period']);
        self::assertSame(self::NOW, (int) $row['paidUntil']);
        self::assertSame(10.0, (float) $row['amount']);
        self::assertNull($row['couponId']);
    }

    public function testFirstPeriodIsInvoicedChargedAndPaidAMonthAhead(): void
    {
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod();
        $row = $this->row('subscription', $subscription->getSubscriptionId());
        $invoice = $this->rows('SELECT * FROM invoice')[0];

        self::assertSame('ok', $row['status']);
        self::assertSame(1, (int) $row['period']);
        self::assertSame($this->plusMonth(self::NOW), (int) $row['paidUntil']);
        self::assertSame($this->plusMonth(self::NOW), (int) $row['invoicedUntil']);
        self::assertSame('paid', $invoice['status']);
        self::assertSame(10.0, (float) $invoice['amount']);
        self::assertSame(7, (int) $invoice['userId']);
        self::assertSame('Test Subscription', $invoice['description']);
        self::assertSame([(int) $invoice['id']], $this->gateway->paid);
    }

    public function testYearlyPlanAddsAYear(): void
    {
        $subscription = $this->subscribe($this->plan(100.0, 'year'))->nextPeriod();

        self::assertSame(
            strtotime('+1 year', self::NOW),
            (int) $this->row('subscription', $subscription->getSubscriptionId())['paidUntil']
        );
    }

    public function testDeclinedChargeMarksSubscriptionOverdueAndInvoiceFailed(): void
    {
        $this->gateway->mode = FakeGateway::DECLINE;
        $subscription = $this->subscribe($this->plan(10.0));

        try {
            $subscription->nextPeriod();
            self::fail('A declined charge must throw');
        } catch (TransactionDeclined) {
        }

        self::assertSame('overdue', $this->row('subscription', $subscription->getSubscriptionId())['status']);
        self::assertSame('fail', $this->rows('SELECT status FROM invoice')[0]['status']);
    }

    public function testPendingChargeDoesNotExtendPaidTimeUntilConfirmed(): void
    {
        $this->gateway->mode = FakeGateway::PENDING;
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod();

        $row = $this->row('subscription', $subscription->getSubscriptionId());
        self::assertSame('new', $row['status']);
        self::assertSame(self::NOW, (int) $row['paidUntil']);
    }

    public function testFreePeriodFromCouponIsPaidWithoutTheGateway(): void
    {
        $planId = $this->plan(10.0);
        $subscription = $this->subscribe($planId, $this->coupon($planId, 100, 'percent', 1))->nextPeriod();

        self::assertSame([], $this->gateway->paid);
        $invoice = $this->rows('SELECT * FROM invoice')[0];
        self::assertSame('paid', $invoice['status']);
        self::assertSame(0.0, (float) $invoice['amount']);
        self::assertSame(10.0, (float) $invoice['couponValue']);
        self::assertStringContainsString('Applied on 01/15/2026', $invoice['couponText']);
        self::assertSame('ok', $this->row('subscription', $subscription->getSubscriptionId())['status']);
    }

    public function testCouponDiscountAppliesOnlyToItsPeriods(): void
    {
        $planId = $this->plan(10.0);
        $subscription = $this->subscribe($planId, $this->coupon($planId, 50, 'percent', 1));
        $subscription->nextPeriod();
        Env::freezeTime($this->plusMonth(self::NOW));
        $subscription->nextPeriod();

        self::assertSame([5.0, 10.0], array_map(
            static fn ($row) => (float) $row['amount'],
            $this->rows('SELECT amount FROM invoice ORDER BY id')
        ));
    }

    public function testCreatingWithACouponCountsOneUse(): void
    {
        $planId = $this->plan(10.0);
        $coupon = $this->coupon($planId, 10);
        $subscription = $this->subscribe($planId, $coupon);

        self::assertSame(1, (int) $this->row('coupon', (int) $coupon->id)['timesUsed']);
        self::assertSame((int) $coupon->id, (int) $this->row('subscription', $subscription->getSubscriptionId())['couponId']);
    }

    public function testReloadingAndKeepingThePlanDoesNotCountTheCouponAgain(): void
    {
        $planId = $this->plan(10.0);
        $coupon = $this->coupon($planId, 10);
        $id = $this->subscribe($planId, $coupon)->getSubscriptionId();

        (new Subscription())->setSubscriptionId($id)->usingPaymentGateway($this->gateway)->changePlan($planId);

        self::assertSame(1, (int) $this->row('coupon', (int) $coupon->id)['timesUsed']);
    }

    public function testChangePlanBillsTheNewPlanAtOnce(): void
    {
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod();
        $yearly = $this->plan(100.0, 'year');

        $subscription->changePlan($yearly);

        $row = $this->row('subscription', $subscription->getSubscriptionId());
        self::assertSame($yearly, (int) $row['plan']);
        self::assertSame(100.0, (float) $row['price']);
        self::assertSame(1, (int) $row['period']);
        self::assertSame(strtotime('+1 year', self::NOW), (int) $row['paidUntil']);
        self::assertSame([10.0, 100.0], array_map(
            static fn ($r) => (float) $r['amount'],
            $this->rows('SELECT amount FROM invoice ORDER BY id')
        ));
    }

    public function testFailedPlanChangeRestoresEverythingAndDropsTheInvoice(): void
    {
        $planId = $this->plan(10.0);
        $coupon = $this->coupon($planId, 10);
        $subscription = $this->subscribe($planId, $coupon)->nextPeriod();
        $before = $this->row('subscription', $subscription->getSubscriptionId());

        $this->gateway->mode = FakeGateway::DECLINE;
        try {
            $subscription->withCoupon(null)->changePlan($this->plan(20.0));
            self::fail('A declined charge must throw');
        } catch (TransactionDeclined) {
        }

        self::assertSame($before, $this->row('subscription', $subscription->getSubscriptionId()));
        self::assertSame(1, \count($this->rows('SELECT id FROM invoice')));
        self::assertSame($planId, (int) $subscription->getPlan()->id);
    }

    public function testCancelKeepsPaidTimeAndDeletesWhenNothingIsLeft(): void
    {
        $paid = $this->subscribe($this->plan(10.0))->nextPeriod();
        $paid->cancel();
        self::assertSame('cancelled', $this->row('subscription', $paid->getSubscriptionId())['status']);

        $unpaid = $this->subscribe($this->plan(10.0));
        $unpaid->cancel();
        self::assertSame([], $this->row('subscription', $unpaid->getSubscriptionId()));
    }

    public function testAddDaysMovesBothDates(): void
    {
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod()->addDays(10);
        $row = $this->row('subscription', $subscription->getSubscriptionId());

        self::assertSame($this->plusMonth(self::NOW) + 10 * self::DAY, (int) $row['paidUntil']);
        self::assertSame($this->plusMonth(self::NOW) + 10 * self::DAY, (int) $row['invoicedUntil']);

        $subscription->addDaysTill(self::NOW + 99);
        self::assertSame(self::NOW + 99, (int) $this->row('subscription', $subscription->getSubscriptionId())['paidUntil']);
    }

    public function testRefundSpreadsOverNewestInvoices(): void
    {
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod();
        Env::freezeTime(self::NOW + self::DAY);
        $subscription->nextPeriod();

        self::assertSame(20.0, $subscription->getMaxRefund());
        $subscription->refund(15.0);

        $invoices = $this->rows('SELECT status, refund FROM invoice ORDER BY id');
        self::assertSame(['partialRefund', 5.0], [$invoices[0]['status'], (float) $invoices[0]['refund']]);
        self::assertSame(['fullRefund', 10.0], [$invoices[1]['status'], (float) $invoices[1]['refund']]);
        self::assertSame(5.0, $subscription->getMaxRefund());
    }

    public function testRefundingMoreThanWasPaidThrows(): void
    {
        $subscription = $this->subscribe($this->plan(10.0))->nextPeriod();

        $this->expectException(InsufficientAmountToRefund::class);
        $subscription->refund(25.0);
    }

    public function testCreateWithoutPlanIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new Subscription())->forUser(1)->create();
    }

    public function testChargingWithoutGatewayIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new Subscription())->forUser(1)->toPlan($this->plan(10.0))->create()->nextPeriod();
    }
}
