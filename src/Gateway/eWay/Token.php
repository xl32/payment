<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\eWay;

use CodeIT\Payment\BankCard;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;
use CodeIT\Payment\Gateway\SavedCardsTrait;
use CodeIT\Payment\Gateway\eWay\Model\TokenTable;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Logger;
use CodeIT\Payment\Model\TransactionTable;
use Eway\Rapid;
use Eway\Rapid\Contract\Client;
use Eway\Rapid\Enum\ApiMethod;
use Eway\Rapid\Enum\TransactionType;
use Psr\Log\LoggerInterface;

/**
 * eWay Rapid token payments (needs eway/eway-rapid-php and the eWayToken table).
 *
 * Config: ['apiKey' => ..., 'apiPassword' => ..., 'sandbox' => true,
 * 'logger' => optional PSR-3 logger].
 *
 * Refunds are not supported: refund() always throws NotImplemented. Refund in the
 * eWay merchant interface instead.
 */
class Token implements GatewayInterface
{
    use SavedCardsTrait;

    public const PAYMENT_METHOD_NAME = 'eWay';

    private const ERRORS_AUTHENTICATION = ['V6111'];
    private const ERRORS_BAD_CARD = ['V6040', 'V6100', 'V6101', 'V6102', 'V6110', 'V6116'];

    protected array $config = [];
    protected ?Client $eWayClient = null;

    /**
     * @throws Exception\NotConfigured
     */
    public function setConfig(array $config): static
    {
        if (empty($config['apiKey']) || empty($config['apiPassword'])) {
            throw new Exception\NotConfigured('No eWay details configured');
        }
        $this->config = $config;
        $this->eWayClient = null;

        return $this;
    }

    /** Replaces the SDK client (tests). */
    public function setEWayClient(Client $client): static
    {
        $this->eWayClient = $client;

        return $this;
    }

    /**
     * Saves a card at eWay and locally (replacing the user's previous card).
     *
     * @param array{firstName: string, lastName: string, address?: string, address2?: string,
     *     city?: string, state?: string, zip?: string, country: string} $billingAddress
     *     country is a two-letter ISO code
     * @throws Exception\ExceptionInterface
     */
    public function create(
        int|string $userId,
        string $cardNumber,
        int|string $expireMonth,
        int|string $expireYear,
        string $cvv,
        array $billingAddress
    ): static {
        if (!BankCard::luhnCheck($cardNumber)) {
            throw new Exception\BadCreditCardNumber();
        }

        $address = $billingAddress + ['address' => '', 'address2' => '', 'city' => '', 'state' => '', 'zip' => ''];
        $name = trim($address['firstName'] . ' ' . $address['lastName']);
        $month = sprintf('%02d', (int) $expireMonth);
        $year = sprintf('%02d', (int) $expireYear % 100);

        $response = $this->client()->createCustomer(ApiMethod::DIRECT, [
            'Reference' => (string) $userId,
            'FirstName' => $address['firstName'],
            'LastName' => $address['lastName'],
            'Street1' => $address['address'],
            'Street2' => $address['address2'],
            'City' => $address['city'],
            'State' => $address['state'],
            'PostalCode' => $address['zip'],
            'Country' => strtolower($address['country']),
            'CardDetails' => [
                'Name' => $name,
                'Number' => preg_replace('/\D/', '', $cardNumber),
                'ExpiryMonth' => $month,
                'ExpiryYear' => $year,
                'CVN' => $cvv,
            ],
        ]);
        $this->assertNoErrors($response, "createCustomer for user $userId");

        $token = (string) ($response->Customer->TokenCustomerID ?? '');
        if ($token === '') {
            throw new Exception\HTTPError('eWay returned no customer token');
        }
        Logger::fine("createCustomer succeeded for user $userId");

        $this->getCardTable()->create([
            'id' => $userId,
            'userId' => $userId,
            'expires' => BankCard::getExpirationTime($month, $year),
            'cardType' => BankCard::getType($cardNumber),
            'cardNumber' => BankCard::getMaskedNumber($cardNumber),
            'cardExpireMonth' => $month,
            'cardExpireYear' => 2000 + (int) $year,
            'token' => $token,
            'name' => $name,
            'address' => $address['address'],
            'address2' => $address['address2'],
            'city' => $address['city'],
            'state' => $address['state'],
            'zip' => $address['zip'],
            'country' => $address['country'],
        ]);

        return $this;
    }

    /** eWay has no API to delete a token: this forgets it locally. */
    public function delete(string $token): void
    {
        $this->getCardTable()->delete(['token' => $token]);
        Logger::fine('eWay token deleted');
    }

    public function deleteCard(int|string $userId): static
    {
        $this->getCardTable()->deleteById($userId);

        return $this;
    }

    public function deleteCardsByUser(int|string $userId): static
    {
        $this->getCardTable()->delete(['userId' => $userId]);

        return $this;
    }

    /**
     * Charges the invoice user's saved card and marks the invoice paid.
     *
     * @throws Exception\ExceptionInterface
     */
    public function pay(InvoiceTable $invoice): void
    {
        $card = $this->cardForInvoice($invoice);
        $response = $this->client()->createTransaction(ApiMethod::DIRECT, [
            'Customer' => ['TokenCustomerID' => $card->token],
            // in cents: $27.00 is 2700
            'Payment' => ['TotalAmount' => (int) round((float) $invoice->amount * 100)],
            'TransactionType' => TransactionType::PURCHASE,
        ]);
        $this->assertNoErrors($response, 'createTransaction for invoice ' . $invoice->getId());
        if (!$response->TransactionStatus) {
            throw new Exception\TransactionDeclined((string) ($response->ResponseMessage ?? null) ?: null);
        }

        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => self::PAYMENT_METHOD_NAME,
            'txnNumber' => (string) $response->TransactionID,
            'authCode' => $response->AuthorisationCode ?? null,
            'type' => TransactionTable::TYPE_COMPLETED,
            'amount' => (float) $invoice->amount,
        ]);
        $invoice->markPaid(substr((string) $card->cardNumber, -4));
    }

    /**
     * @throws Exception\NotImplemented always
     */
    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        throw new Exception\NotImplemented('eWay refunds are not supported: refund in the eWay merchant interface');
    }

    /** @deprecated 2.0.0 use setCardTable() */
    public function setTokenTable(TokenTable $table): TokenTable
    {
        $this->setCardTable($table);

        return $table;
    }

    /** @deprecated 2.0.0 use getCardTable() */
    public function getTokenTable(): AbstractCreditCardTable
    {
        return $this->getCardTable();
    }

    protected function createCardTable(): AbstractCreditCardTable
    {
        return new TokenTable();
    }

    protected function client(): Client
    {
        if (!$this->config && !$this->eWayClient) {
            throw new Exception\NotConfigured('No eWay details configured');
        }

        return $this->eWayClient ??= Rapid::createClient(
            $this->config['apiKey'],
            $this->config['apiPassword'],
            empty($this->config['sandbox']) ? Client::MODE_PRODUCTION : Client::MODE_SANDBOX,
            ($this->config['logger'] ?? null) instanceof LoggerInterface ? $this->config['logger'] : null
        );
    }

    /**
     * @throws Exception\ExceptionInterface
     */
    private function assertNoErrors(?object $response, string $context): void
    {
        if ($response === null) {
            throw new Exception\HTTPError();
        }

        $errors = array_map('trim', $response->getErrors());
        if (!$errors) {
            return;
        }

        $codes = implode(', ', $errors);
        Logger::error("$context failed. Codes: $codes");
        if (array_intersect($errors, self::ERRORS_AUTHENTICATION)) {
            throw new Exception\AuthenticationFailed('Unauthorised API access, account not PCI certified');
        }
        if (array_intersect($errors, self::ERRORS_BAD_CARD)) {
            throw new Exception\BadCreditCardNumber("Card rejected by eWay: $codes");
        }

        throw new Exception\TransactionDeclined($codes);
    }
}
