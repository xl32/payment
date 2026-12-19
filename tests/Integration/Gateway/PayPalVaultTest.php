<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration\Gateway;

use CodeIT\Payment\Gateway\Exception\NoCreditCardsFound;
use CodeIT\Payment\Gateway\PayPal\Auth;
use CodeIT\Payment\Gateway\PayPal\PayPalVault;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Model\TransactionTable;
use CodeIT\Payment\Subscription;
use CodeIT\PaymentTest\Integration\DatabaseTestCase;
use PayPal\Transport\PayPalRestCall;

final class PayPalVaultTest extends DatabaseTestCase
{
    private PayPalVault $vault;
    /** @var list<array{string, string, array}> path, method, body */
    public array $calls = [];
    /** @var list<array> */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $restCall = new class ($test) extends PayPalRestCall {
            public function __construct(private PayPalVaultTest $test)
            {
            }

            public function execute($handlers = [], $path = '', $method = '', $data = '', $headers = [])
            {
                $this->test->calls[] = [$path, $method, json_decode((string) $data, true) ?? []];

                return json_encode(array_shift($this->test->answers) ?? []);
            }
        };
        $this->vault = (new PayPalVault())
            ->setAuth((new Auth())->setConfig(['clientId' => 'id', 'clientSecret' => 'secret', 'mode' => 'sandbox']))
            ->setRestCall($restCall);
    }

    private function saveCard(): void
    {
        $this->answers[] = [
            'id' => 'CARD-1AB',
            'type' => 'visa',
            'number' => 'xxxxxxxxxxxx1111',
            'expire_month' => '6',
            'expire_year' => '2030',
            'valid_until' => '2029-12-31T00:00:00Z',
        ];
        $this->vault->create(7, '4111111111111111', 6, 2030, '123', 'Ann', 'Lee');
    }

    public function testSavingACardStoresTheVaultId(): void
    {
        $this->saveCard();

        $card = $this->vault->getCard(7);
        self::assertSame(['CARD-1AB', 'xxxxxxxxxxxx1111', 'Ann Lee'], [$card->token, $card->cardNumber, $card->name]);
        self::assertSame(strtotime('2029-12-31T00:00:00Z'), (int) $card->expires, 'the earlier of vault validity and card expiry');
        self::assertSame(['/v1/vault/credit-cards', 'POST'], [$this->calls[0][0], $this->calls[0][1]]);
        self::assertSame('visa', $this->calls[0][2]['type']);
    }

    public function testChargeLeavesInvoicePendingUntilIpn(): void
    {
        $this->saveCard();
        $this->answers[] = ['id' => 'PAY-1', 'state' => 'approved'];

        $subscription = (new Subscription())->forUser(7)->toPlan($this->plan(12.0))
            ->usingPaymentGateway($this->vault)->create()->nextPeriod();

        $invoice = $this->rows('SELECT * FROM invoice')[0];
        self::assertSame(['pending', '1111'], [$invoice['status'], $invoice['paidWithCardLast4Digits']]);
        self::assertSame('new', $this->row('subscription', $subscription->getSubscriptionId())['status']);
        $payment = end($this->calls);
        self::assertSame('/v1/payments/payment', $payment[0]);
        self::assertEquals(['total' => '12.00', 'currency' => 'USD'], $payment[2]['transactions'][0]['amount']);
        self::assertSame('CARD-1AB', $payment[2]['payer']['funding_instruments'][0]['credit_card_token']['credit_card_id']);
    }

    public function testRefundUsesTheCompletedSale(): void
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 7, 'amount' => 30, 'status' => 'paid']);
        (new TransactionTable())->create(['invoiceId' => $invoice->getId(), 'txnNumber' => 'SALE-9', 'amount' => 30]);
        $this->answers[] = ['id' => 'REF-1', 'state' => 'completed'];

        $this->vault->refund($invoice, 10.0);

        self::assertSame('/v1/payments/sale/SALE-9/refund', $this->calls[0][0]);
        self::assertEquals(['total' => '10.00', 'currency' => 'USD'], $this->calls[0][2]['amount']);
    }

    public function testNoSavedCard(): void
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 8, 'amount' => 5]);

        $this->expectException(NoCreditCardsFound::class);
        $this->vault->pay($invoice);
    }
}
