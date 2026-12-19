<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\PayPal;

use CodeIT\Payment\BankCard;
use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;
use CodeIT\Payment\Gateway\PayPal\Model\PayPalVaultTable;
use CodeIT\Payment\Gateway\SavedCardsTrait;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Logger;
use CodeIT\Payment\Model\TransactionTable;
use PayPal\Api\Address;
use PayPal\Api\Amount;
use PayPal\Api\CreditCard;
use PayPal\Api\CreditCardToken;
use PayPal\Api\FundingInstrument;
use PayPal\Api\Payer;
use PayPal\Api\Payment;
use PayPal\Api\RefundRequest;
use PayPal\Api\Sale;
use PayPal\Api\Transaction;
use PayPal\Exception\PayPalConnectionException;
use PayPal\Transport\PayPalRestCall;

/**
 * PayPal REST vault: saves a card at PayPal and charges it each period (needs
 * paypal/rest-api-sdk-php and the PayPalVault table).
 *
 * pay() leaves the invoice pending: PayPal confirms the sale through IPN, and IPN
 * marks the invoice paid. A refund likewise shows up when PayPal's IPN arrives.
 */
class PayPalVault implements GatewayInterface
{
    use SavedCardsTrait;

    protected ?Auth $auth = null;
    private ?PayPalRestCall $restCall = null;

    public function setAuth(Auth $auth): static
    {
        $this->auth = $auth;

        return $this;
    }

    /** Replaces the HTTP transport (tests). */
    public function setRestCall(?PayPalRestCall $restCall): static
    {
        $this->restCall = $restCall;

        return $this;
    }

    /**
     * Saves a card in the PayPal vault and locally (replacing the user's previous card).
     *
     * @throws Exception\BadCreditCardNumber
     * @throws PayPalConnectionException
     */
    public function create(
        int|string $userId,
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv,
        ?string $firstName = null,
        ?string $lastName = null,
        ?Address $billingAddress = null
    ): static {
        if (!BankCard::luhnCheck($cardNumber)) {
            throw new Exception\BadCreditCardNumber();
        }

        $year = (int) $expireYear < 100 ? (int) $expireYear + 2000 : (int) $expireYear;
        $card = (new CreditCard())
            ->setType(BankCard::getType($cardNumber))
            ->setNumber(preg_replace('/\D/', '', $cardNumber))
            ->setExpireMonth((int) $expireMonth)
            ->setExpireYear($year)
            ->setCvv2($cvv);
        if ($firstName) {
            $card->setFirstName($firstName);
        }
        if ($lastName) {
            $card->setLastName($lastName);
        }
        if ($billingAddress) {
            $card->setBillingAddress($billingAddress);
        }

        $card->create($this->apiContext(), $this->restCall);

        $expires = BankCard::getExpirationTime($expireMonth, $year);
        if ($card->getValidUntil()) {
            $expires = min($expires, (int) strtotime($card->getValidUntil()));
        }

        $this->getCardTable()->create([
            'id' => $userId,
            'userId' => $userId,
            'expires' => $expires,
            'cardType' => $card->getType(),
            'cardNumber' => $card->getNumber(),
            'cardExpireMonth' => $card->getExpireMonth(),
            'cardExpireYear' => $card->getExpireYear(),
            'token' => $card->getId(),
            'name' => trim($firstName . ' ' . $lastName),
            'address' => $billingAddress?->getLine1(),
            'address2' => $billingAddress?->getLine2(),
            'city' => $billingAddress?->getCity(),
            'state' => $billingAddress?->getState(),
            'zip' => $billingAddress?->getPostalCode(),
        ]);

        return $this;
    }

    /**
     * Starts a sale on the invoice user's saved card; the invoice becomes pending
     * until PayPal's IPN confirms it.
     *
     * @throws Exception\NoCreditCardsFound
     * @throws PayPalConnectionException
     */
    public function pay(InvoiceTable $invoice): void
    {
        $card = $this->cardForInvoice($invoice);

        $payer = (new Payer())
            ->setPaymentMethod('credit_card')
            ->setFundingInstruments([
                (new FundingInstrument())->setCreditCardToken((new CreditCardToken())->setCreditCardId($card->token)),
            ]);
        $transaction = (new Transaction())
            ->setAmount($this->amount((float) $invoice->amount))
            ->setInvoiceNumber((string) $invoice->getId())
            ->setDescription(trim(Env::siteName() . ' subscription'));

        Logger::info(sprintf('Invoice %d: PayPal vault sale of %.2f', $invoice->getId(), $invoice->amount));
        try {
            (new Payment())
                ->setIntent('sale')
                ->setPayer($payer)
                ->setTransactions([$transaction])
                ->create($this->apiContext(), $this->restCall);
        } catch (PayPalConnectionException $e) {
            Logger::error(sprintf(
                'Invoice %d: PayPal vault sale failed: %s %s',
                $invoice->getId(),
                $e->getMessage(),
                $e->getData()
            ));
            throw $e;
        }

        $invoice->set([
            'paidWithCardLast4Digits' => substr((string) $card->cardNumber, -4),
            'status' => InvoiceTable::STATUS_PENDING,
        ]);
    }

    /**
     * Refunds the invoice's sale at PayPal. The refund transaction is recorded when
     * PayPal's IPN for it arrives.
     *
     * @throws Exception\InsufficientAmountToRefund
     * @throws PayPalConnectionException
     */
    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        $invoice->assertRefundable($refundAmount);
        $txnNumber = (new TransactionTable())->findCompletedTxnNumber((int) $invoice->getId())
            ?? throw new Exception\InsufficientAmountToRefund($refundAmount, null, 'No completed transactions found');

        (new Sale())
            ->setId($txnNumber)
            ->refundSale(
                (new RefundRequest())->setAmount($this->amount($refundAmount)),
                $this->apiContext(),
                $this->restCall
            );
    }

    /**
     * Deletes a user's saved card from the vault and locally.
     *
     * @throws PayPalConnectionException
     */
    public function deleteCard(int|string $userId): static
    {
        $card = $this->getCard($userId);
        $this->getCardTable()->deleteById($card->id);
        (new CreditCard())->setId($card->token)->delete($this->apiContext(), $this->restCall);

        return $this;
    }

    /** Deletes every saved card of a user: locally first, so a vault error cannot leave it usable. */
    public function deleteCardsByUser(int|string $userId): static
    {
        foreach ($this->getCardTable()->find([['userId', '=', $userId]]) as $card) {
            $this->getCardTable()->deleteById($card->id);
            try {
                (new CreditCard())->setId($card->token)->delete($this->apiContext(), $this->restCall);
            } catch (PayPalConnectionException $e) {
                Logger::warning("PayPal vault card {$card->id} not deleted remotely: {$e->getMessage()}");
            }
        }

        return $this;
    }

    /** @deprecated 2.0.0 use BankCard::luhnCheck() */
    public static function luhnCheck(string $cardNumber): bool
    {
        return BankCard::luhnCheck($cardNumber);
    }

    /** @deprecated 2.0.0 use setCardTable() */
    public function setPayPalVaultTable(PayPalVaultTable $table): PayPalVaultTable
    {
        $this->setCardTable($table);

        return $table;
    }

    /** @deprecated 2.0.0 use getCardTable() */
    public function getPayPalVaultTable(): AbstractCreditCardTable
    {
        return $this->getCardTable();
    }

    protected function createCardTable(): AbstractCreditCardTable
    {
        return new PayPalVaultTable();
    }

    private function apiContext(): \PayPal\Rest\ApiContext
    {
        $auth = $this->auth ?? throw new Exception\NotConfigured('No PayPal Auth set: call setAuth()');

        return $auth->getApiContext();
    }

    private function amount(float $total): Amount
    {
        return (new Amount())->setCurrency(Env::currency())->setTotal(number_format($total, 2, '.', ''));
    }
}
