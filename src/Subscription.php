<?php

declare(strict_types=1);

namespace CodeIT\Payment;

use CodeIT\Payment\Coupon\CouponInterface;
use CodeIT\Payment\Coupon\Discount;
use CodeIT\Payment\Coupon\Model\CouponTable;
use CodeIT\Payment\Gateway\Exception\InsufficientAmountToRefund;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Model\SubscriptionPlanTable;
use CodeIT\Payment\Model\SubscriptionTable;

/**
 * Subscription lifecycle: create, bill each period, change plan or coupon, refund,
 * cancel.
 *
 *     $subscription = (new Subscription())
 *         ->forUser($userId)
 *         ->toPlan($planId)
 *         ->withCoupon($coupon)          // optional
 *         ->usingPaymentGateway($gateway)
 *         ->create()
 *         ->nextPeriod();                // invoice and charge the first period
 *
 * Billing rule: a gateway charges an invoice and marks it paid (or pending, when the
 * gateway confirms later, e.g. PayPal IPN). This class then moves paidUntil forward
 * for a paid invoice, or marks the subscription overdue when the charge failed.
 */
class Subscription
{
    /** Invoices older than this are not refunded. */
    public const REFUND_WINDOW = '190 days ago';

    protected ?int $subscriptionId = null;
    protected ?int $userId = null;
    protected ?GatewayInterface $gateway = null;
    protected ?SubscriptionTable $subscriptionTable = null;
    protected ?InvoiceTable $invoiceTable = null;
    protected ?CouponInterface $coupon = null;
    /** Whether the coupon was set or removed since the subscription was loaded. */
    protected bool $couponChanged = false;
    protected ?SubscriptionPlanTable $plan = null;
    protected ?Discount $discount = null;

    public function getSubscriptionId(): ?int
    {
        return $this->subscriptionId;
    }

    /** Loads an existing subscription with its plan and coupon. */
    public function setSubscriptionId(int|string $subscriptionId): static
    {
        $table = $this->getSubscriptionTable();
        $table->setId($subscriptionId);
        $this->subscriptionId = (int) $subscriptionId;
        $this->withCoupon($table->couponId ? new CouponTable($table->couponId) : null, false);
        $this->toPlan((int) $table->plan);

        return $this;
    }

    public function usingPaymentGateway(GatewayInterface $gateway): static
    {
        $this->gateway = $gateway;

        return $this;
    }

    public function setSubscriptionTable(SubscriptionTable $subscriptionTable): SubscriptionTable
    {
        return $this->subscriptionTable = $subscriptionTable;
    }

    public function getSubscriptionTable(): SubscriptionTable
    {
        return $this->subscriptionTable ??= new SubscriptionTable();
    }

    public function setInvoiceTable(InvoiceTable $invoiceTable): InvoiceTable
    {
        return $this->invoiceTable = $invoiceTable;
    }

    public function getInvoiceTable(): InvoiceTable
    {
        return $this->invoiceTable ??= new InvoiceTable();
    }

    public function getDiscount(): Discount
    {
        return $this->discount ??= new Discount();
    }

    /**
     * @param bool $couponChanged false when only loading the stored coupon
     */
    public function withCoupon(?CouponInterface $coupon, bool $couponChanged = true): static
    {
        $this->coupon = $coupon;
        $this->couponChanged = $couponChanged;
        $this->getDiscount()->setCoupon($coupon);

        return $this;
    }

    public function getCoupon(): ?CouponInterface
    {
        return $this->coupon;
    }

    public function forUser(int|string $userId): static
    {
        $this->userId = (int) $userId;

        return $this;
    }

    public function toPlan(int|string $planId): static
    {
        $this->plan = new SubscriptionPlanTable($planId);
        $this->getDiscount()->setSubscriptionPlan($this->plan);

        return $this;
    }

    public function getPlan(): ?SubscriptionPlanTable
    {
        return $this->plan;
    }

    /**
     * Stores a new subscription (status new, period 0, nothing paid). Call
     * nextPeriod() to invoice and charge the first period.
     */
    public function create(): static
    {
        if (!$this->userId || !$this->plan) {
            throw new \LogicException('Call forUser() and toPlan() before create()');
        }

        $now = Env::now();
        $id = $this->getSubscriptionTable()->create([
            'userId' => $this->userId,
            'start' => $now,
            'couponId' => $this->coupon?->getId(),
            'paidUntil' => $now,
            'invoicedUntil' => $now,
            'plan' => $this->plan->getId(),
            'price' => $this->plan->getPrice(),
            'amount' => $this->getPriceForPeriod(1),
            'period' => 0,
            'status' => SubscriptionTable::STATUS_NEW,
            'couponChanged' => $this->coupon ? $now : null,
        ]);

        $coupon = $this->coupon;
        $this->setSubscriptionId($id);
        $coupon?->used();

        return $this;
    }

    /**
     * Moves the subscription to another plan (and to the coupon set with withCoupon()).
     *
     * Unpaid invoices are paid first. On a real plan change the old period is closed
     * and the first period of the new plan is invoiced and charged at once. If any
     * charge fails, the subscription is restored and the exception is rethrown.
     */
    public function changePlan(int|string $planId): static
    {
        $planId = (int) $planId;
        $oldPlanId = (int) $this->plan?->id;
        $planChanged = $planId !== $oldPlanId;
        $table = $this->getSubscriptionTable();
        $backup = [
            'plan' => $table->plan,
            'price' => $table->price,
            'amount' => $table->amount,
            'couponId' => $table->couponId,
            'period' => $table->period,
            'paidUntil' => $table->paidUntil,
            'invoicedUntil' => $table->invoicedUntil,
            'status' => $table->status,
            'couponChanged' => $table->couponChanged,
        ];

        $this->toPlan($planId);
        $lock = 'subscriptionPlan' . $this->subscriptionId;
        $table->getLock($lock);
        try {
            $table->set([
                'plan' => $planId,
                'price' => $this->plan->getPrice(),
                'amount' => $this->getPriceForPeriod(1),
                'couponId' => $this->coupon?->getId(),
            ]);
            Logger::info("Subscription {$this->subscriptionId}: changePlan() $oldPlanId -> $planId");
            $this->payForUnpaidInvoices();
            if ($planChanged) {
                $now = Env::now();
                $table->set(['paidUntil' => $now, 'invoicedUntil' => $now, 'period' => 0]);
                $this->nextPeriod(true);
            }
            if ($this->couponChanged) {
                $table->set(['couponChanged' => $this->coupon ? Env::now() : null]);
                $this->coupon?->used();
                $this->couponChanged = false;
            }
        } catch (\Throwable $e) {
            Logger::error(sprintf(
                'Subscription %d: changePlan(): reverted to plan %d (%s: %s)',
                $this->subscriptionId,
                $oldPlanId,
                $e::class,
                $e->getMessage()
            ));
            $table->set($backup);
            $this->toPlan((int) $backup['plan']);
            throw $e;
        } finally {
            $table->releaseLock($lock);
        }

        return $this;
    }

    /** Charges every new or failed invoice of this subscription. */
    public function payForUnpaidInvoices(): static
    {
        $table = $this->getSubscriptionTable();
        $table->getLock('paymentCron', false, 1);
        try {
            $unpaid = $this->getInvoiceTable()->findSimple([
                ['subscription', '=', $this->subscriptionId],
                ['status', 'IN', [InvoiceTable::STATUS_NEW, InvoiceTable::STATUS_FAIL]],
            ], 0, 0, 'id');
            foreach ($unpaid as $row) {
                $invoice = $this->getInvoiceTable();
                $invoice->setId($row->id);
                $this->charge($invoice);
            }
        } finally {
            $table->releaseLock('paymentCron');
        }

        return $this;
    }

    /**
     * Opens the next period: creates its invoice and charges it. A zero invoice
     * (free period) is marked paid without the gateway.
     *
     * @param bool $deleteInvoiceOnError drop the invoice when the charge fails
     */
    public function nextPeriod(bool $deleteInvoiceOnError = false): static
    {
        Logger::info("Subscription {$this->subscriptionId}: nextPeriod()");
        $subscription = $this->getSubscriptionTable();
        $subscription->setId($this->subscriptionId);
        $subscription->nextPeriod();
        $period = (int) $subscription->period;
        $amount = $this->getPriceForPeriod($period);

        $invoice = $this->getInvoiceTable();
        $invoice->create([
            'created' => Env::now(),
            'status' => InvoiceTable::STATUS_NEW,
            'amount' => $amount,
            'subscription' => $subscription->getId(),
            'period' => $period,
            'couponText' => $this->couponText(),
            'couponValue' => round((float) $subscription->price - $amount, 2),
            'userId' => $subscription->userId,
            'description' => trim(Env::siteName() . ' Subscription'),
        ]);

        try {
            $this->charge($invoice);
        } catch (\Throwable $e) {
            if ($deleteInvoiceOnError) {
                $invoice->deleteById($invoice->getId());
            }
            throw $e;
        }

        return $this;
    }

    /** Extends paidUntil by one plan period for a paid invoice; reactivates the subscription. */
    public function nextPeriodPaid(InvoiceTable $invoice): static
    {
        if (!$invoice->subscription) {
            return $this;
        }

        $subscription = $this->getSubscriptionTable();
        $subscription->setId($invoice->subscription);
        $plan = new SubscriptionPlanTable($subscription->plan);
        $paidUntil = $plan->addPeriodTo((int) $subscription->paidUntil);

        $status = $subscription->status;
        if (
            $status === SubscriptionTable::STATUS_NEW
            || ($status === SubscriptionTable::STATUS_OVERDUE && $paidUntil > Env::now())
        ) {
            $status = SubscriptionTable::STATUS_OK;
        }

        $subscription->set(['paidUntil' => $paidUntil, 'status' => $status]);

        return $this;
    }

    /** Marks the invoice failed and the subscription overdue. */
    public function nextPeriodUnpaid(InvoiceTable $invoice): static
    {
        $invoice->set(['status' => InvoiceTable::STATUS_FAIL]);
        if (!$invoice->subscription) {
            return $this;
        }

        $subscription = $this->getSubscriptionTable();
        $subscription->setId($invoice->subscription);
        $subscription->set(['status' => SubscriptionTable::STATUS_OVERDUE]);

        return $this;
    }

    /** Gives free days: moves both invoicedUntil and paidUntil forward. */
    public function addDays(int $days): static
    {
        if ($days <= 0) {
            return $this;
        }

        $table = $this->getSubscriptionTable();
        $invoicedUntil = strtotime("+$days days", (int) $table->invoicedUntil);
        $paidUntil = strtotime("+$days days", (int) $table->paidUntil);
        $table->set(['invoicedUntil' => $invoicedUntil, 'paidUntil' => $paidUntil]);
        Logger::info(sprintf(
            'Subscription %d, added %d days. Invoiced until %s, paid until %s',
            $this->subscriptionId,
            $days,
            date('Y-m-d', $invoicedUntil),
            date('Y-m-d', $paidUntil)
        ));

        return $this;
    }

    /** Sets both invoicedUntil and paidUntil to a timestamp. */
    public function addDaysTill(int $timestamp): static
    {
        $this->getSubscriptionTable()->set(['invoicedUntil' => $timestamp, 'paidUntil' => $timestamp]);
        Logger::info(sprintf(
            'Subscription %d, set invoicedUntil and paidUntil to %s',
            $this->subscriptionId,
            date('Y-m-d H:i:s', $timestamp)
        ));

        return $this;
    }

    public function getPriceForPeriod(int $periodNumber = 1): float
    {
        return $this->getDiscount()->getPriceForPeriod($periodNumber);
    }

    /**
     * Stops renewal. The subscription stays usable until paidUntil, and is deleted
     * at once when nothing is left of the paid time.
     */
    public function cancel(): static
    {
        $table = $this->getSubscriptionTable();
        $table->set(['status' => SubscriptionTable::STATUS_CANCELLED]);
        if ((int) $table->paidUntil <= Env::now()) {
            $this->delete();
        }

        return $this;
    }

    public function delete(): void
    {
        $this->getSubscriptionTable()->deleteById($this->subscriptionId);
    }

    /**
     * Refunds an amount spread over the newest refundable invoices.
     *
     * @throws InsufficientAmountToRefund when the invoices could not cover it
     */
    public function refund(float $amount): static
    {
        Logger::info(sprintf('Trying to refund subscription %d, amount %.2f', $this->subscriptionId, $amount));
        $left = round($amount, 2);
        $invoiceTable = $this->getInvoiceTable();
        $invoices = $invoiceTable->findSimple([
            ['created', '>', strtotime(self::REFUND_WINDOW, Env::now())],
            'amount > refund',
            ['subscription', '=', $this->subscriptionId],
        ], 0, 0, 'created desc', $total, ['id', 'amount', 'refund']);

        foreach ($invoices as $row) {
            if ($left <= 0) {
                break;
            }
            $refundAmount = round(min($left, (float) $row->amount - (float) $row->refund), 2);
            $invoiceTable->setId($row->id);
            try {
                $this->requireGateway()->refund($invoiceTable, $refundAmount);
                $left = round($left - $refundAmount, 2);
            } catch (\Throwable $e) {
                Logger::error(sprintf(
                    'Cannot refund subscription %d, invoice %d, amount %.2f: %s',
                    $this->subscriptionId,
                    $row->id,
                    $refundAmount,
                    $e->getMessage()
                ));
            }
        }

        if ($left > 0) {
            Logger::error(sprintf('Refund subscription %d: %.2f left', $this->subscriptionId, $left));
            throw new InsufficientAmountToRefund($amount, $left);
        }

        Logger::info(sprintf('Refund subscription %d: successful', $this->subscriptionId));

        return $this;
    }

    /** Amount still refundable on invoices paid in the last 180 days. */
    public function getMaxRefund(): float
    {
        return $this->getInvoiceTable()->getMaxAmountForRefund(
            (int) $this->subscriptionId,
            strtotime('180 days ago', Env::now())
        );
    }

    /**
     * Charges one invoice and records the outcome on the subscription.
     *
     * @throws \Throwable whatever the gateway threw, after the subscription was marked overdue
     */
    protected function charge(InvoiceTable $invoice): void
    {
        if ((float) $invoice->amount <= 0) {
            Logger::info(sprintf('Invoice %d: amount is <= 0, marked paid', $invoice->getId()));
            $invoice->markPaid();
            $this->nextPeriodPaid($invoice);

            return;
        }

        try {
            $this->requireGateway()->pay($invoice);
        } catch (\Throwable $e) {
            Logger::error(sprintf(
                'Invoice %d: payment failed: %s: %s',
                $invoice->getId(),
                $e::class,
                $e->getMessage()
            ));
            $this->nextPeriodUnpaid($invoice);
            throw $e;
        }

        if ($invoice->status === InvoiceTable::STATUS_PAID) {
            $this->nextPeriodPaid($invoice);
        }
    }

    private function requireGateway(): GatewayInterface
    {
        return $this->gateway ?? throw new \LogicException('No payment gateway: call usingPaymentGateway()');
    }

    private function couponText(): ?string
    {
        if (!$this->coupon instanceof CouponTable) {
            return null;
        }

        $since = $this->getSubscriptionTable()->couponChanged;

        return $this->coupon->name . "\n"
            . ($since ? 'Applied on ' . date('m/d/Y', (int) $since) . "\n" : '')
            . $this->coupon->description;
    }
}
