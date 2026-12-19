<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration\Gateway;

use CodeIT\Payment\Gateway\eWay\Token;
use CodeIT\Payment\Gateway\Exception\AuthenticationFailed;
use CodeIT\Payment\Gateway\Exception\BadCreditCardNumber;
use CodeIT\Payment\Gateway\Exception\NotConfigured;
use CodeIT\Payment\Gateway\Exception\NotImplemented;
use CodeIT\Payment\Gateway\Exception\TransactionDeclined;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Subscription;
use CodeIT\PaymentTest\Integration\DatabaseTestCase;
use Eway\Rapid\Contract\Client;
use Eway\Rapid\Model\Response\CreateCustomerResponse;
use Eway\Rapid\Model\Response\CreateTransactionResponse;
use PHPUnit\Framework\MockObject\Stub;

final class EWayTokenTest extends DatabaseTestCase
{
    private Token $token;
    private Client&Stub $client;
    /** @var list<array> */
    private array $sent = [];

    private const ADDRESS = [
        'firstName' => 'Ann',
        'lastName' => 'Lee',
        'address' => '1 George St',
        'city' => 'Sydney',
        'state' => 'NSW',
        'zip' => '2000',
        'country' => 'AU',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->createStub(Client::class);
        $this->token = (new Token())->setConfig(['apiKey' => 'k', 'apiPassword' => 'p', 'sandbox' => true])
            ->setEWayClient($this->client);
    }

    private function customerResponse(array $attributes): void
    {
        $this->client->method('createCustomer')->willReturnCallback(function ($method, $customer) use ($attributes) {
            $this->sent[] = $customer;

            return new CreateCustomerResponse($attributes);
        });
    }

    private function transactionResponse(array $attributes): void
    {
        $this->client->method('createTransaction')->willReturnCallback(function ($method, $transaction) use ($attributes) {
            $this->sent[] = $transaction;

            return new CreateTransactionResponse($attributes);
        });
    }

    private function saveCard(): void
    {
        $this->customerResponse(['Customer' => ['TokenCustomerID' => '916581234567']]);
        $this->token->create(7, '4444333322221111', '3', '2031', '123', self::ADDRESS);
    }

    public function testSavingACardStoresTheTokenAndMaskedNumber(): void
    {
        $this->saveCard();

        $card = $this->token->getCard(7);
        self::assertSame(['916581234567', '************1111', 'visa', '03', 2031, 'AU', 'Ann Lee'], [
            $card->token,
            $card->cardNumber,
            $card->cardType,
            $card->cardExpireMonth,
            (int) $card->cardExpireYear,
            $card->country,
            $card->name,
        ]);
        self::assertSame(['Number' => '4444333322221111', 'ExpiryMonth' => '03', 'ExpiryYear' => '31'], array_intersect_key(
            $this->sent[0]['CardDetails'],
            array_flip(['Number', 'ExpiryMonth', 'ExpiryYear'])
        ));
        self::assertSame('au', $this->sent[0]['Country']);
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function errorCases(): iterable
    {
        yield 'not PCI certified' => ['V6111', AuthenticationFailed::class];
        yield 'invalid card number' => ['V6110', BadCreditCardNumber::class];
        yield 'several codes' => ['V6101,V6102', BadCreditCardNumber::class];
        yield 'anything else' => ['S5000', TransactionDeclined::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorCases')]
    public function testErrorCodesMapToExceptions(string $errors, string $exception): void
    {
        $this->customerResponse(['Errors' => $errors]);

        $this->expectException($exception);
        $this->token->create(7, '4444333322221111', 3, 2031, '123', self::ADDRESS);
    }

    public function testSubscriptionChargesTheTokenInCents(): void
    {
        $this->saveCard();
        $this->transactionResponse(['TransactionID' => 11223344, 'TransactionStatus' => true, 'AuthorisationCode' => 'A1']);

        (new Subscription())->forUser(7)->toPlan($this->plan(27.0))->usingPaymentGateway($this->token)->create()->nextPeriod();

        self::assertSame(['TokenCustomerID' => '916581234567'], $this->sent[1]['Customer']);
        self::assertSame(2700, $this->sent[1]['Payment']['TotalAmount']);
        self::assertSame('paid', $this->rows('SELECT status FROM invoice')[0]['status']);
        $transaction = $this->rows('SELECT * FROM "transaction"')[0];
        self::assertSame(['eWay', '11223344', 'A1'], [$transaction['paymentMethod'], $transaction['txnNumber'], $transaction['authCode']]);
    }

    public function testUnsuccessfulTransactionIsDeclined(): void
    {
        $this->saveCard();
        $this->transactionResponse(['TransactionID' => 1, 'TransactionStatus' => false, 'ResponseMessage' => 'D4451']);
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 7, 'amount' => 5]);

        $this->expectException(TransactionDeclined::class);
        $this->expectExceptionMessage('D4451');
        $this->token->pay($invoice);
    }

    public function testRefundIsNotSupported(): void
    {
        $this->expectException(NotImplemented::class);
        $this->token->refund(new InvoiceTable(), 1.0);
    }

    public function testDeleteForgetsTheTokenLocally(): void
    {
        $this->saveCard();
        $this->token->delete('916581234567');

        self::assertFalse($this->token->hasCard(7));
    }

    public function testConfigWithoutCredentialsIsRefused(): void
    {
        $this->expectException(NotConfigured::class);
        (new Token())->setConfig(['sandbox' => true]);
    }
}
