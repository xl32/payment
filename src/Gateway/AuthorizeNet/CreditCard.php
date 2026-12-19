<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\AuthorizeNet;

use CodeIT\Payment\BankCard;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use net\authorize\api\contract\v1 as AnetAPI;

/**
 * One-off Authorize.Net card charge: the card is not saved.
 *
 *     $gateway->setCreditCard($number, '06', 2030, '123')
 *         ->setBillingAddress('Ann', 'Lee', '', '1 Main St', 'Austin', '73301', 'TX', 'US', '5125550100')
 *         ->pay($invoice);
 */
class CreditCard extends AbstractAuthorizeNetPayment
{
    protected ?string $creditCardNumber = null;
    protected ?string $creditCardCVV = null;
    protected ?string $creditCardExpMonth = null;
    protected ?int $creditCardExpYear = null;
    protected ?AnetAPI\CustomerAddressType $billingAddress = null;
    protected ?AnetAPI\CustomerAddressType $shippingAddress = null;

    public function getBillingAddress(): ?AnetAPI\CustomerAddressType
    {
        return $this->billingAddress;
    }

    public function setBillingAddress(
        string $firstName,
        string $lastName,
        string $company,
        string $address,
        string $city,
        string $zip,
        string $state,
        string $country,
        string $phoneNumber
    ): static {
        $this->billingAddress = $this->address(
            $firstName,
            $lastName,
            $company,
            $address,
            $city,
            $zip,
            $state,
            $country
        );
        $this->billingAddress->setPhoneNumber(preg_replace('/\D/', '', $phoneNumber));

        return $this;
    }

    public function getShippingAddress(): ?AnetAPI\CustomerAddressType
    {
        return $this->shippingAddress;
    }

    /** The phone number is not sent: Authorize.Net rejects valid US numbers on ship-to. */
    public function setShippingAddress(
        string $firstName,
        string $lastName,
        string $company,
        string $address,
        string $city,
        string $zip,
        string $state,
        string $country,
        string $phoneNumber = ''
    ): static {
        $this->shippingAddress = $this->address(
            $firstName,
            $lastName,
            $company,
            $address,
            $city,
            $zip,
            $state,
            $country
        );

        return $this;
    }

    /**
     * @param int|string $expireYear YYYY or YY
     * @throws Exception\BadCreditCardNumber
     */
    public function setCreditCard(
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv
    ): static {
        if (!BankCard::luhnCheck($cardNumber)) {
            throw new Exception\BadCreditCardNumber();
        }

        $this->creditCardNumber = preg_replace('/\D/', '', $cardNumber);
        $this->creditCardExpMonth = sprintf('%02d', (int) $expireMonth);
        $this->creditCardExpYear = (int) $expireYear < 100 ? (int) $expireYear + 2000 : (int) $expireYear;
        $this->creditCardCVV = $cvv;

        return $this;
    }

    public function pay(InvoiceTable $invoice): void
    {
        if ($this->creditCardNumber === null) {
            throw new Exception\BadCreditCardNumber('No credit card set: call setCreditCard()');
        }

        $creditCard = new AnetAPI\CreditCardType();
        $creditCard->setCardNumber($this->creditCardNumber);
        $creditCard->setExpirationDate($this->creditCardExpYear . '-' . $this->creditCardExpMonth);
        $creditCard->setCardCode($this->creditCardCVV);
        $payment = new AnetAPI\PaymentType();
        $payment->setCreditCard($creditCard);

        $request = new AnetAPI\TransactionRequestType();
        $request->setTransactionType('authCaptureTransaction');
        $request->setPayment($payment);
        if ($this->billingAddress) {
            $request->setBillTo($this->billingAddress);
        }
        if ($this->shippingAddress) {
            $request->setShipTo($this->shippingAddress);
        }

        $this->payInvoiceWithTransactionRequest($invoice, $request);
        $invoice->markPaid(substr($this->creditCardNumber, -4));
    }

    /** One-off charges are refunded in the Authorize.Net merchant interface. */
    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        throw new Exception\NotImplemented();
    }

    private function address(
        string $firstName,
        string $lastName,
        string $company,
        string $address,
        string $city,
        string $zip,
        string $state,
        string $country
    ): AnetAPI\CustomerAddressType {
        $type = new AnetAPI\CustomerAddressType();
        $type->setFirstName($firstName);
        $type->setLastName($lastName);
        $type->setCompany($company);
        $type->setAddress($address);
        $type->setCity($city);
        $type->setZip($zip);
        $type->setState($state);
        $type->setCountry($country);

        return $type;
    }
}
