<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\AuthorizeNet;

use CodeIT\Payment\BankCard;
use CodeIT\Payment\Gateway\AuthorizeNet\Model\CIMTable;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;
use CodeIT\Payment\Gateway\SavedCardsTrait;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Logger;
use CodeIT\Payment\Model\TransactionTable;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;

/**
 * Authorize.Net Customer Information Manager: saves a card once, then charges it
 * every period. Needs the authorizeNetCIM table.
 *
 *     $cim->createPaymentProfile($userId, $number, '06', 2030, '123', $billingAddress);
 *     $subscription->usingPaymentGateway($cim)->nextPeriod();
 */
class CIM extends AbstractAuthorizeNetPayment
{
    use SavedCardsTrait;

    /**
     * Creates the customer profile with a first payment profile.
     *
     * @return string customer profile id (the existing one when the user already has a profile)
     * @throws Exception\ExceptionInterface
     */
    public function createCustomerProfile(
        int|string $userId,
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv,
        ?AnetAPI\CustomerAddressType $billingAddress = null
    ): string {
        $this->assertCard($cardNumber);

        $customerProfile = new AnetAPI\CustomerProfileType();
        $customerProfile->setMerchantCustomerId((string) $userId);
        $customerProfile->setPaymentProfiles([
            $this->paymentProfile($cardNumber, $expireMonth, $expireYear, $cvv, $billingAddress),
        ]);

        $request = new AnetAPI\CreateCustomerProfileRequest();
        $request->setMerchantAuthentication($this->getAuthentication());
        $request->setProfile($customerProfile);
        $request->setValidationMode('liveMode');

        try {
            /** @var AnetAPI\CreateCustomerProfileResponse $response */
            $response = $this->assertOk(
                $this->send(new AnetController\CreateCustomerProfileController($request)),
                "createCustomerProfile for user $userId"
            );
        } catch (Exception\TransactionDeclined $e) {
            // E00039: the profile exists already, reuse it
            if (preg_match('/duplicate record with ID (\d+)/', $e->getMessage(), $matches)) {
                return $matches[1];
            }
            throw $e;
        }

        $customerProfileId = (string) $response->getCustomerProfileId();
        Logger::fine("createCustomerProfile succeeded for user $userId: $customerProfileId");

        return $customerProfileId;
    }

    /**
     * Saves a card for a user (replacing the previous one), creating the customer
     * profile when needed.
     *
     * @throws Exception\ExceptionInterface
     */
    public function createPaymentProfile(
        int|string $userId,
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv,
        ?AnetAPI\CustomerAddressType $billingAddress = null,
        bool $retried = false
    ): static {
        $this->assertCard($cardNumber);
        $expireMonth = sprintf('%02d', (int) $expireMonth);
        $customerProfileId = $this->hasCard($userId) ? (string) $this->getCard($userId)->customerProfileId : '';
        if ($customerProfileId === '') {
            $customerProfileId = $this->createCustomerProfile(
                $userId,
                $cardNumber,
                $expireMonth,
                $expireYear,
                $cvv,
                $billingAddress
            );
        }

        $request = new AnetAPI\CreateCustomerPaymentProfileRequest();
        $request->setMerchantAuthentication($this->getAuthentication());
        $request->setCustomerProfileId($customerProfileId);
        $request->setPaymentProfile(
            $this->paymentProfile($cardNumber, $expireMonth, $expireYear, $cvv, $billingAddress)
        );
        $request->setValidationMode('liveMode');

        /** @var AnetAPI\CreateCustomerPaymentProfileResponse|null $response */
        $response = $this->send(new AnetController\CreateCustomerPaymentProfileController($request));
        try {
            $this->assertOk($response, "createPaymentProfile for user $userId");
        } catch (Exception\TransactionDeclined $e) {
            // E00039: this card is saved already: drop the old payment profile and retry once
            if (!$retried && str_starts_with($e->getMessage(), 'E00039') && $response?->getCustomerPaymentProfileId()) {
                $this->deleteCustomerPaymentProfile(
                    $customerProfileId,
                    (string) $response->getCustomerPaymentProfileId()
                );

                return $this->createPaymentProfile(
                    $userId,
                    $cardNumber,
                    $expireMonth,
                    $expireYear,
                    $cvv,
                    $billingAddress,
                    true
                );
            }
            throw $e;
        }

        $profileId = (string) $response->getCustomerPaymentProfileId();
        Logger::fine("createPaymentProfile succeeded for user $userId: $customerProfileId/$profileId");

        $this->getCardTable()->create([
            'id' => $userId,
            'userId' => $userId,
            'expires' => BankCard::getExpirationTime($expireMonth, $expireYear),
            'cardType' => BankCard::getType($cardNumber),
            'cardNumber' => BankCard::getMaskedNumber($cardNumber),
            'cardExpireMonth' => $expireMonth,
            'cardExpireYear' => (int) $expireYear < 100 ? (int) $expireYear + 2000 : (int) $expireYear,
            'customerProfileId' => $customerProfileId,
            'token' => $profileId,
            'name' => $billingAddress
                ? trim($billingAddress->getFirstName() . ' ' . $billingAddress->getLastName())
                : null,
            'address' => $billingAddress?->getAddress(),
            'city' => $billingAddress?->getCity(),
            'state' => $billingAddress?->getState(),
            'zip' => $billingAddress?->getZip(),
        ]);

        return $this;
    }

    /**
     * Deletes a payment profile at Authorize.Net and the saved card using it.
     *
     * @throws Exception\ExceptionInterface
     */
    public function deleteCustomerPaymentProfile(string $customerProfileId, string $customerPaymentProfileId): void
    {
        $request = new AnetAPI\DeleteCustomerPaymentProfileRequest();
        $request->setMerchantAuthentication($this->getAuthentication());
        $request->setCustomerProfileId($customerProfileId);
        $request->setCustomerPaymentProfileId($customerPaymentProfileId);

        $this->assertOk(
            $this->send(new AnetController\DeleteCustomerPaymentProfileController($request)),
            "deleteCustomerPaymentProfile $customerProfileId/$customerPaymentProfileId"
        );
        Logger::fine("deleteCustomerPaymentProfile succeeded: $customerProfileId/$customerPaymentProfileId");
        $this->getCardTable()->delete(['token' => $customerPaymentProfileId]);
    }

    /**
     * Charges the invoice user's saved card and marks the invoice paid.
     *
     * @throws Exception\ExceptionInterface
     */
    public function pay(InvoiceTable $invoice): void
    {
        $card = $this->cardForInvoice($invoice);

        $profile = new AnetAPI\CustomerProfilePaymentType();
        $profile->setCustomerProfileId((string) $card->customerProfileId);
        $paymentProfile = new AnetAPI\PaymentProfileType();
        $paymentProfile->setPaymentProfileId((string) $card->token);
        $profile->setPaymentProfile($paymentProfile);

        $request = new AnetAPI\TransactionRequestType();
        $request->setTransactionType('authCaptureTransaction');
        $request->setProfile($profile);

        $this->payInvoiceWithTransactionRequest($invoice, $request);
        $invoice->markPaid(substr((string) $card->cardNumber, -4));
    }

    /**
     * Refunds a settled transaction; an unsettled one can only be voided in full.
     *
     * @throws Exception\ExceptionInterface
     */
    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        $invoice->assertRefundable($refundAmount);
        try {
            $transaction = $this->refundOrVoid($invoice, $refundAmount, false);
        } catch (Exception\ExceptionInterface $e) {
            if (round((float) $invoice->amount, 2) !== round($refundAmount, 2)) {
                throw $e; // a partial amount cannot be voided
            }
            $transaction = $this->refundOrVoid($invoice, $refundAmount, true);
        }

        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => self::PAYMENT_METHOD_NAME,
            'txnNumber' => (string) $transaction->getTransId(),
            'authCode' => (string) $transaction->getAuthCode(),
            'type' => TransactionTable::TYPE_REFUNDED,
            'amount' => -$refundAmount,
        ]);
        $invoice->recalcRefund();
    }

    /**
     * @param bool $void true to void (unsettled), false to refund (settled)
     * @throws Exception\ExceptionInterface
     */
    public function refundOrVoid(
        InvoiceTable $invoice,
        float $refundAmount,
        bool $void = false
    ): AnetAPI\TransactionResponseType {
        $txnNumber = (new TransactionTable())->findCompletedTxnNumber((int) $invoice->getId())
            ?? throw new Exception\InsufficientAmountToRefund($refundAmount, null, 'No completed transactions found');

        $creditCard = new AnetAPI\CreditCardType();
        $creditCard->setCardNumber(sprintf('%04d', (int) $invoice->paidWithCardLast4Digits));
        $creditCard->setExpirationDate('XXXX');
        $payment = new AnetAPI\PaymentType();
        $payment->setCreditCard($creditCard);

        $transactionRequest = new AnetAPI\TransactionRequestType();
        $transactionRequest->setTransactionType($void ? 'voidTransaction' : 'refundTransaction');
        $transactionRequest->setAmount(number_format($refundAmount, 2, '.', ''));
        $transactionRequest->setRefTransId($txnNumber);
        $transactionRequest->setPayment($payment);

        $request = new AnetAPI\CreateTransactionRequest();
        $request->setMerchantAuthentication($this->getAuthentication());
        $request->setTransactionRequest($transactionRequest);

        return $this->getTransactionResponse($this->send(new AnetController\CreateTransactionController($request)));
    }

    /**
     * Deletes a user's saved card at Authorize.Net and locally.
     *
     * @throws Exception\ExceptionInterface
     */
    public function deleteCard(int|string $userId): static
    {
        $card = $this->getCard($userId);
        Logger::info("Deleting card of user $userId: {$card->cardNumber}");
        $this->deleteCustomerPaymentProfile((string) $card->customerProfileId, (string) $card->token);

        return $this;
    }

    /** Deletes every saved card of a user; failures are logged, not thrown. */
    public function deleteCardsByUser(int|string $userId): static
    {
        foreach ($this->getCardTable()->find([['userId', '=', $userId]]) as $card) {
            try {
                $this->deleteCustomerPaymentProfile((string) $card->customerProfileId, (string) $card->token);
            } catch (\Throwable $e) {
                Logger::error("Cannot delete card {$card->id}: {$e->getMessage()}");
            }
        }

        return $this;
    }

    /** @deprecated 2.0.0 use setCardTable() */
    public function setCIMTable(CIMTable $table): CIMTable
    {
        $this->setCardTable($table);

        return $table;
    }

    /** @deprecated 2.0.0 use getCardTable() */
    public function getCIMTable(): AbstractCreditCardTable
    {
        return $this->getCardTable();
    }

    protected function createCardTable(): AbstractCreditCardTable
    {
        return new CIMTable();
    }

    private function assertCard(string $cardNumber): void
    {
        if (!BankCard::luhnCheck($cardNumber)) {
            throw new Exception\BadCreditCardNumber();
        }
    }

    private function paymentProfile(
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv,
        ?AnetAPI\CustomerAddressType $billingAddress
    ): AnetAPI\CustomerPaymentProfileType {
        $year = (int) $expireYear < 100 ? (int) $expireYear + 2000 : (int) $expireYear;
        $creditCard = new AnetAPI\CreditCardType();
        $creditCard->setCardNumber(preg_replace('/\D/', '', $cardNumber));
        $creditCard->setExpirationDate(sprintf('%04d-%02d', $year, (int) $expireMonth));
        $creditCard->setCardCode($cvv);

        $payment = new AnetAPI\PaymentType();
        $payment->setCreditCard($creditCard);

        $profile = new AnetAPI\CustomerPaymentProfileType();
        $profile->setCustomerType('individual');
        if ($billingAddress && $billingAddress->getAddress()) {
            $profile->setBillTo($billingAddress);
        }
        $profile->setPayment($payment);

        return $profile;
    }
}
