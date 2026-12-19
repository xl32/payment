<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\AuthorizeNet;

use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception as GatewayException;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Logger;
use CodeIT\Payment\Model\TransactionTable;
use net\authorize\api\constants\ANetEnvironment;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;
use net\authorize\api\controller\base\ApiOperationBase;
use net\authorize\util\LogFactory;

/**
 * Shared Authorize.Net plumbing (needs authorizenet/authorizenet).
 *
 * Config: ['apiLoginId' => ..., 'transactionKey' => ..., 'sandbox' => true,
 * 'logFile' => optional SDK log path].
 */
abstract class AbstractAuthorizeNetPayment implements GatewayInterface
{
    public const PAYMENT_METHOD_NAME = 'AuthorizeNet';

    protected array $config = [];
    protected ?AnetAPI\MerchantAuthenticationType $authentication = null;
    protected ?string $responseCode = null;
    protected ?string $transactionId = null;
    protected ?string $authCode = null;
    protected ?string $customerIPAddress = null;

    public function setConfig(array $config): static
    {
        $this->config = $config;
        $this->authentication = null;
        if (!empty($config['logFile']) && \is_string($config['logFile'])) {
            LogFactory::getLog(static::class)->setLogFile($config['logFile']);
        }

        return $this;
    }

    public function getTransactionId(): ?string
    {
        return $this->transactionId;
    }

    public function getAuthCode(): ?string
    {
        return $this->authCode;
    }

    public function getResponseCode(): ?string
    {
        return $this->responseCode;
    }

    public function getCustomerIPAddress(): ?string
    {
        return $this->customerIPAddress;
    }

    /** Sent with each charge; Authorize.Net fraud filters use it. */
    public function setCustomerIPAddress(string $customerIPAddress): static
    {
        $this->customerIPAddress = $customerIPAddress;

        return $this;
    }

    /**
     * @throws GatewayException\NotConfigured
     */
    protected function getAuthentication(): AnetAPI\MerchantAuthenticationType
    {
        if (empty($this->config['apiLoginId']) || empty($this->config['transactionKey'])) {
            throw new GatewayException\NotConfigured('No AuthorizeNet details configured');
        }

        if (!$this->authentication) {
            $this->authentication = new AnetAPI\MerchantAuthenticationType();
            $this->authentication->setName($this->config['apiLoginId']);
            $this->authentication->setTransactionKey($this->config['transactionKey']);
        }

        return $this->authentication;
    }

    /** Sends a request to Authorize.Net. Tests override this. */
    protected function send(ApiOperationBase $controller): ?AnetAPI\ANetApiResponseType
    {
        return $controller->executeWithApiResponse(
            empty($this->config['sandbox']) ? ANetEnvironment::PRODUCTION : ANetEnvironment::SANDBOX
        );
    }

    /**
     * Turns a failed API response into the matching exception; returns the response
     * when it succeeded.
     *
     * @template T of AnetAPI\ANetApiResponseType
     * @param T|null $response
     * @return T
     * @throws GatewayException\ExceptionInterface
     */
    protected function assertOk(?AnetAPI\ANetApiResponseType $response, string $context): AnetAPI\ANetApiResponseType
    {
        if ($response === null) {
            throw new GatewayException\HTTPError();
        }

        $messages = $response->getMessages();
        if ($messages->getResultCode() === 'Ok') {
            return $response;
        }

        $message = $messages->getMessage()[0] ?? null;
        $code = $message?->getCode() ?? '';
        $text = $message?->getText() ?? 'Unknown error';
        $transactionError = $response instanceof AnetAPI\CreateTransactionResponse
            ? ($response->getTransactionResponse()?->getErrors()[0] ?? null)
            : null;
        if ($transactionError) {
            $text .= ' ' . $transactionError->getErrorText();
        }
        Logger::error("$context failed. Code is $code, $text");

        throw match (true) {
            $code === 'E00007' => new GatewayException\AuthenticationFailed($text),
            str_contains($text, 'card number is invalid') => new GatewayException\BadCreditCardNumber($text),
            str_contains(strtolower($text), 'duplicate') && $code !== 'E00039'
                => new GatewayException\DuplicateTransaction($text),
            default => new GatewayException\TransactionDeclined(trim("$code: $text")),
        };
    }

    /**
     * Approved (1) or held for review (4) transaction response.
     *
     * @throws GatewayException\ExceptionInterface
     */
    protected function getTransactionResponse(
        ?AnetAPI\CreateTransactionResponse $response
    ): AnetAPI\TransactionResponseType {
        $response = $this->assertOk($response, 'createTransaction');
        $transaction = $response->getTransactionResponse() ?? throw new GatewayException\HTTPError();
        if (!\in_array((string) $transaction->getResponseCode(), ['1', '4'], true)) {
            $error = $transaction->getErrors()[0] ?? null;
            throw new GatewayException\TransactionDeclined(
                $error ? $error->getErrorCode() . ': ' . $error->getErrorText() : null
            );
        }

        return $transaction;
    }

    /**
     * Charges an invoice with a prepared transaction request and records the
     * transaction.
     *
     * @throws GatewayException\ExceptionInterface
     */
    protected function payInvoiceWithTransactionRequest(
        InvoiceTable $invoice,
        AnetAPI\TransactionRequestType $transactionRequest
    ): AnetAPI\TransactionResponseType {
        $amount = number_format((float) $invoice->amount, 2, '.', '');
        $transactionRequest->setAmount($amount);

        $order = new AnetAPI\OrderType();
        $order->setInvoiceNumber((string) $invoice->getId());
        $order->setDescription((string) $invoice->description);
        $transactionRequest->setOrder($order);
        if ($this->customerIPAddress) {
            $transactionRequest->setCustomerIP($this->customerIPAddress);
        }

        Logger::info('Trying to pay invoice #' . $invoice->getId() . ' with amount ' . $amount);
        $request = new AnetAPI\CreateTransactionRequest();
        $request->setMerchantAuthentication($this->getAuthentication());
        $request->setTransactionRequest($transactionRequest);

        $transaction = $this->getTransactionResponse(
            $this->send(new AnetController\CreateTransactionController($request))
        );
        $this->transactionId = (string) $transaction->getTransId();
        $this->authCode = (string) $transaction->getAuthCode();
        $this->responseCode = (string) $transaction->getResponseCode();

        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => self::PAYMENT_METHOD_NAME,
            'txnNumber' => $this->transactionId,
            'authCode' => $this->authCode,
            'type' => TransactionTable::TYPE_COMPLETED,
            'amount' => (float) $invoice->amount,
            'created' => Env::now(),
            'currency' => Env::currency(),
        ]);

        return $transaction;
    }
}
