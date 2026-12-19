<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration\Gateway;

use CodeIT\Payment\Gateway\AuthorizeNet\CreditCard;
use CodeIT\Payment\Gateway\Exception\BadCreditCardNumber;
use CodeIT\Payment\Gateway\Exception\NotImplemented;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\PaymentTest\Integration\DatabaseTestCase;
use CodeIT\PaymentTest\Support\AnetResponses;
use net\authorize\api\contract\v1\ANetApiResponseType;
use net\authorize\api\controller\base\ApiOperationBase;

final class AuthorizeNetCreditCardTest extends DatabaseTestCase
{
    public ?object $request = null;

    private function gateway(): CreditCard
    {
        $test = $this;

        return (new class ($test) extends CreditCard {
            public function __construct(private AuthorizeNetCreditCardTest $test)
            {
            }

            protected function send(ApiOperationBase $controller): ?ANetApiResponseType
            {
                $this->test->request = \Closure::bind(fn () => $this->apiRequest, $controller, ApiOperationBase::class)();

                return AnetResponses::transaction('1', '70001');
            }
        })->setConfig(['apiLoginId' => 'login', 'transactionKey' => 'key', 'sandbox' => true]);
    }

    public function testOneOffChargeWithAddresses(): void
    {
        $invoice = new InvoiceTable();
        $invoice->create(['userId' => 1, 'amount' => 42.5, 'description' => 'Order 1']);
        $gateway = $this->gateway()
            ->setCreditCard('4111-1111-1111-1111', 2, 30, '321')
            ->setBillingAddress('Ann', 'Lee', 'ACME', '1 Main St', 'Austin', '73301', 'TX', 'US', '(512) 555-0100')
            ->setShippingAddress('Bob', 'Lee', '', '2 Main St', 'Austin', '73301', 'TX', 'US')
            ->setCustomerIPAddress('203.0.113.9');

        $gateway->pay($invoice);

        $request = $this->request->getTransactionRequest();
        self::assertSame(['42.50', '2030-02', '5125550100', 'Bob', '203.0.113.9', (string) $invoice->getId()], [
            $request->getAmount(),
            $request->getPayment()->getCreditCard()->getExpirationDate(),
            $request->getBillTo()->getPhoneNumber(),
            $request->getShipTo()->getFirstName(),
            $request->getCustomerIP(),
            $request->getOrder()->getInvoiceNumber(),
        ]);
        self::assertSame(['paid', '1111'], [$invoice->status, $invoice->paidWithCardLast4Digits]);
        self::assertSame(['70001', 'AUTH1', '1'], [$gateway->getTransactionId(), $gateway->getAuthCode(), $gateway->getResponseCode()]);
    }

    public function testPayWithoutCard(): void
    {
        $this->expectException(BadCreditCardNumber::class);
        $this->gateway()->pay(new InvoiceTable());
    }

    public function testRefundIsNotSupported(): void
    {
        $this->expectException(NotImplemented::class);
        $this->gateway()->refund(new InvoiceTable(), 1.0);
    }
}
