<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration\Gateway;

use CodeIT\Payment\Gateway\AuthorizeNet\CIM;
use CodeIT\Payment\Gateway\Exception\AuthenticationFailed;
use CodeIT\Payment\Gateway\Exception\BadCreditCardNumber;
use CodeIT\Payment\Gateway\Exception\NoCreditCardsFound;
use CodeIT\Payment\Gateway\Exception\NotConfigured;
use CodeIT\Payment\Gateway\Exception\TransactionDeclined;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Subscription;
use CodeIT\PaymentTest\Integration\DatabaseTestCase;
use CodeIT\PaymentTest\Support\AnetResponses;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\contract\v1\ANetApiResponseType;
use net\authorize\api\controller\base\ApiOperationBase;

final class AuthorizeNetCIMTest extends DatabaseTestCase
{
    /** @var list<ANetApiResponseType|null> */
    public array $responses = [];
    /** @var list<object> */
    public array $requests = [];
    private CIM $cim;

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->cim = new class ($test) extends CIM {
            public function __construct(private AuthorizeNetCIMTest $test)
            {
            }

            protected function send(ApiOperationBase $controller): ?ANetApiResponseType
            {
                $this->test->requests[] = \Closure::bind(fn () => $this->apiRequest, $controller, ApiOperationBase::class)();

                return array_shift($this->test->responses);
            }
        };
        $this->cim->setConfig(['apiLoginId' => 'login', 'transactionKey' => 'key', 'sandbox' => true]);
    }

    private function address(): AnetAPI\CustomerAddressType
    {
        $address = new AnetAPI\CustomerAddressType();
        $address->setFirstName('Ann');
        $address->setLastName('Lee');
        $address->setAddress('1 Main St');
        $address->setCity('Austin');
        $address->setState('TX');
        $address->setZip('73301');

        return $address;
    }

    private function saveCard(int $userId = 7): void
    {
        $this->responses = [AnetResponses::customerProfile('CP1'), AnetResponses::paymentProfile('PP1')];
        $this->cim->createPaymentProfile($userId, '4111 1111 1111 1111', 6, 2030, '123', $this->address());
    }

    public function testSavingACardCreatesProfilesAndStoresOnlyTheMaskedNumber(): void
    {
        $this->saveCard();

        $card = $this->cim->getCard(7);
        self::assertSame('************1111', $card->cardNumber);
        self::assertSame(['visa', 'CP1', 'PP1', '06', 2030], [
            $card->cardType,
            $card->customerProfileId,
            $card->token,
            $card->cardExpireMonth,
            (int) $card->cardExpireYear,
        ]);
        self::assertSame(['Ann Lee', 'Austin', 'TX'], [$card->name, $card->city, $card->state]);
        self::assertSame(gmmktime(0, 0, 0, 7, 1, 2030), (int) $card->expires);
        self::assertSame('4111111111111111', $this->requests[1]->getPaymentProfile()->getPayment()->getCreditCard()->getCardNumber());
        self::assertSame('2030-06', $this->requests[1]->getPaymentProfile()->getPayment()->getCreditCard()->getExpirationDate());
    }

    public function testSecondCardReusesTheCustomerProfile(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::paymentProfile('PP2')];
        $this->cim->createPaymentProfile(7, '5105105105105100', '12', 31, '999');

        $card = $this->cim->getCard(7);
        self::assertSame(['mastercard', 'CP1', 'PP2', 2031, null], [
            $card->cardType,
            $card->customerProfileId,
            $card->token,
            (int) $card->cardExpireYear,
            $card->name,
        ]);
        self::assertCount(3, $this->requests);
    }

    public function testExistingCustomerProfileIsReused(): void
    {
        $this->responses = [AnetResponses::error(
            AnetAPI\CreateCustomerProfileResponse::class,
            'E00039',
            'A duplicate record with ID 555 already exists.'
        )];

        self::assertSame('555', $this->cim->createCustomerProfile(7, '4111111111111111', 6, 2030, '123'));
    }

    public function testInvalidCardNeverReachesAuthorizeNet(): void
    {
        $this->expectException(BadCreditCardNumber::class);
        try {
            $this->cim->createPaymentProfile(7, '4111111111111112', 6, 2030, '123');
        } finally {
            self::assertSame([], $this->requests);
        }
    }

    public function testErrorsMapToExceptions(): void
    {
        $this->responses = [AnetResponses::error(AnetAPI\CreateCustomerProfileResponse::class, 'E00007', 'User authentication failed')];
        try {
            $this->cim->createCustomerProfile(7, '4111111111111111', 6, 2030, '123');
            self::fail('expected AuthenticationFailed');
        } catch (AuthenticationFailed) {
        }

        $this->responses = [AnetResponses::error(AnetAPI\CreateCustomerProfileResponse::class, 'E00027', 'The credit card number is invalid.')];
        $this->expectException(BadCreditCardNumber::class);
        $this->cim->createCustomerProfile(7, '4111111111111111', 6, 2030, '123');
    }

    public function testSubscriptionChargesTheSavedCard(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::transaction('1', '60001')];

        $subscription = (new Subscription())->forUser(7)->toPlan($this->plan(19.99))
            ->usingPaymentGateway($this->cim)->create()->nextPeriod();

        $invoice = $this->rows('SELECT * FROM invoice')[0];
        self::assertSame(['paid', '1111', self::NOW], [$invoice['status'], $invoice['paidWithCardLast4Digits'], (int) $invoice['paid']]);
        self::assertSame('ok', $this->row('subscription', $subscription->getSubscriptionId())['status']);
        $transaction = $this->rows('SELECT * FROM "transaction"')[0];
        self::assertSame(['AuthorizeNet', '60001', 'AUTH1', 19.99], [
            $transaction['paymentMethod'],
            $transaction['txnNumber'],
            $transaction['authCode'],
            (float) $transaction['amount'],
        ]);
        $request = end($this->requests)->getTransactionRequest();
        self::assertSame(['19.99', 'CP1', 'PP1'], [
            $request->getAmount(),
            $request->getProfile()->getCustomerProfileId(),
            $request->getProfile()->getPaymentProfile()->getPaymentProfileId(),
        ]);
    }

    public function testDeclinedChargeLeavesSubscriptionOverdue(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::transaction('2', '0', 'This transaction has been declined.')];
        $subscription = (new Subscription())->forUser(7)->toPlan($this->plan())->usingPaymentGateway($this->cim)->create();

        try {
            $subscription->nextPeriod();
            self::fail('expected TransactionDeclined');
        } catch (TransactionDeclined $e) {
            self::assertStringContainsString('declined', $e->getMessage());
        }
        self::assertSame('overdue', $this->row('subscription', $subscription->getSubscriptionId())['status']);
        self::assertSame([], $this->rows('SELECT id FROM "transaction"'));
    }

    public function testNoSavedCard(): void
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 8, 'amount' => 5]);

        $this->expectException(NoCreditCardsFound::class);
        $this->cim->pay($invoice);
    }

    public function testRefundFallsBackToVoidForAnUnsettledFullAmount(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::transaction('1', '60001')];
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 7, 'amount' => 20]);
        $this->cim->pay($invoice);

        $this->responses = [
            AnetResponses::transaction('3', '0', 'The referenced transaction does not meet the criteria for issuing a credit.'),
            AnetResponses::transaction('1', '60002'),
        ];
        $this->cim->refund($invoice, 20.0);

        self::assertSame(['refundTransaction', 'voidTransaction'], array_map(
            static fn ($request) => $request->getTransactionRequest()->getTransactionType(),
            \array_slice($this->requests, -2)
        ));
        self::assertSame('60001', end($this->requests)->getTransactionRequest()->getRefTransId());
        self::assertSame(['fullRefund', 20.0], [$invoice->status, (float) $invoice->refund]);
        self::assertSame(-20.0, (float) $this->rows("SELECT amount FROM \"transaction\" WHERE type = 'Refunded'")[0]['amount']);
    }

    public function testPartialRefundIsNotVoided(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::transaction('1', '60001')];
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 7, 'amount' => 20]);
        $this->cim->pay($invoice);

        $this->responses = [AnetResponses::transaction('3', '0', 'not settled')];
        $this->expectException(TransactionDeclined::class);
        $this->cim->refund($invoice, 5.0);
    }

    public function testDeleteCardRemovesItRemotelyAndLocally(): void
    {
        $this->saveCard();
        $this->responses = [AnetResponses::ok(AnetAPI\DeleteCustomerPaymentProfileResponse::class)];

        $this->cim->deleteCard(7);

        self::assertFalse($this->cim->hasCard(7));
        self::assertSame('PP1', end($this->requests)->getCustomerPaymentProfileId());
    }

    public function testMissingCredentials(): void
    {
        $this->cim->setConfig([]);

        $this->expectException(NotConfigured::class);
        $this->saveCard();
    }
}
