<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Gateway\Exception\BadTransactionCurrency;
use CodeIT\Payment\Gateway\PayPal\IPN;
use CodeIT\Payment\Subscription;
use CodeIT\PaymentTest\Support\FakeGateway;

final class IPNTest extends DatabaseTestCase
{
    private IPN $ipn;
    public string $payPalAnswer = 'VERIFIED';
    /** @var list<string> */
    public array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->ipn = new class ($test) extends IPN {
            public function __construct(private IPNTest $test)
            {
            }

            protected function postToPayPal(string $body): ?string
            {
                $this->test->requests[] = $body;

                return $this->test->payPalAnswer;
            }
        };
        $this->ipn->setConfig(['mode' => 'sandbox']);
    }

    /** A subscription whose first invoice is pending at PayPal. */
    private function pendingInvoice(): array
    {
        $subscription = (new Subscription())->forUser(9)->toPlan($this->plan(10.0))
            ->usingPaymentGateway(new FakeGateway(FakeGateway::PENDING))->create()->nextPeriod();
        $this->db->query('DELETE FROM "transaction"', []);

        return [$subscription->getSubscriptionId(), (int) $this->rows('SELECT id FROM invoice')[0]['id']];
    }

    private function message(int $invoiceId, array $fields = []): array
    {
        return $fields + [
            'payment_status' => 'Completed',
            'mc_gross' => '10.00',
            'mc_currency' => 'USD',
            'mc_fee' => '0.59',
            'txn_id' => '9AB12345',
            'invoice' => (string) $invoiceId,
            'payer_email' => 'payer@example.com',
        ];
    }

    public function testCompletedPaymentPaysTheInvoiceAndExtendsTheSubscription(): void
    {
        [$subscriptionId, $invoiceId] = $this->pendingInvoice();

        self::assertSame('OK', $this->ipn->handle($this->message($invoiceId)));

        self::assertSame('paid', $this->row('invoice', $invoiceId)['status']);
        $subscription = $this->row('subscription', $subscriptionId);
        self::assertSame(['ok', $this->plusMonth(self::NOW)], [$subscription['status'], (int) $subscription['paidUntil']]);
        $transaction = $this->rows('SELECT * FROM "transaction"')[0];
        self::assertSame(['PayPal', '9AB12345', 'Completed', 10.0, 0.59], [
            $transaction['paymentMethod'],
            $transaction['txnNumber'],
            $transaction['type'],
            (float) $transaction['amount'],
            (float) $transaction['paymentFee'],
        ]);
        self::assertStringStartsWith('cmd=_notify-validate&payment_status=Completed', $this->requests[0]);
    }

    public function testRepeatedMessageIsAcknowledgedButAppliedOnce(): void
    {
        [$subscriptionId, $invoiceId] = $this->pendingInvoice();

        $this->ipn->handle($this->message($invoiceId));
        self::assertSame('OK', $this->ipn->handle($this->message($invoiceId)));

        self::assertCount(1, $this->rows('SELECT id FROM "transaction"'));
        self::assertSame($this->plusMonth(self::NOW), (int) $this->row('subscription', $subscriptionId)['paidUntil']);
    }

    public function testRefundMessageRecalculatesTheInvoice(): void
    {
        [, $invoiceId] = $this->pendingInvoice();
        $this->ipn->handle($this->message($invoiceId));

        $this->ipn->handle($this->message($invoiceId, ['payment_status' => 'Refunded', 'mc_gross' => '-4.00', 'txn_id' => 'R1']));

        $invoice = $this->row('invoice', $invoiceId);
        self::assertSame(['partialRefund', 4.0], [$invoice['status'], (float) $invoice['refund']]);
    }

    public function testUnverifiedMessageChangesNothing(): void
    {
        [, $invoiceId] = $this->pendingInvoice();
        $this->payPalAnswer = 'INVALID';

        self::assertSame('IPN Verification error: INVALID', $this->ipn->handle($this->message($invoiceId)));
        self::assertSame('pending', $this->row('invoice', $invoiceId)['status']);
        self::assertSame([], $this->rows('SELECT id FROM "transaction"'));
    }

    public function testMessageForAnotherReceiverIsRefusedBeforeAskingPayPal(): void
    {
        [, $invoiceId] = $this->pendingInvoice();
        $this->ipn->setConfig(['receiverEmail' => 'shop@example.com']);

        self::assertStringContainsString('receiver_email', $this->ipn->handle($this->message($invoiceId, ['receiver_email' => 'x@example.com'])));
        self::assertSame([], $this->requests);
        self::assertSame('OK', $this->ipn->handle($this->message($invoiceId, ['receiver_email' => 'SHOP@example.com'])));
    }

    public function testUnknownInvoiceIsAcknowledged(): void
    {
        self::assertSame('OK', $this->ipn->handle($this->message(404)));
    }

    public function testUntrackedStatusIsIgnored(): void
    {
        [, $invoiceId] = $this->pendingInvoice();

        self::assertSame('OK', $this->ipn->handle($this->message($invoiceId, ['payment_status' => 'Pending'])));
        self::assertSame([], $this->rows('SELECT id FROM "transaction"'));
    }

    public function testUnderpaymentDoesNotPay(): void
    {
        [, $invoiceId] = $this->pendingInvoice();
        $this->ipn->handle($this->message($invoiceId, ['mc_gross' => '9.00']));

        self::assertSame('pending', $this->row('invoice', $invoiceId)['status']);
    }

    public function testOtherCurrencyIsRejected(): void
    {
        [, $invoiceId] = $this->pendingInvoice();

        $this->expectException(BadTransactionCurrency::class);
        $this->ipn->processTransaction($this->message($invoiceId, ['mc_currency' => 'EUR']));
    }
}
