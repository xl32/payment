<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\PayPal;

use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception;
use CodeIT\Payment\Gateway\PayPal\Exception\IPNVerificationError;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Logger;
use CodeIT\Payment\Model\TransactionTable;
use CodeIT\Payment\Subscription;

/**
 * PayPal Instant Payment Notification listener logic.
 *
 * Each message is verified with PayPal, recorded as a transaction once (by
 * txn_id), and applied to its invoice: a completed payment marks the invoice paid
 * and extends the subscription; a refund recalculates the invoice refund.
 *
 * Config: ['mode' => 'sandbox'|'live', 'receiverEmail' => optional: when set, IPNs
 * for another PayPal account are refused].
 */
class IPN
{
    public const RESPONSE_OK = 'OK';

    protected array $config = [];

    public function setConfig(array $config): static
    {
        $this->config = $config;

        return $this;
    }

    public function getPayPalURL(): string
    {
        return \in_array($this->config['mode'] ?? 'live', ['sandbox', 'beta-sandbox'], true)
            ? 'www.sandbox.paypal.com'
            : 'www.paypal.com';
    }

    /**
     * Processes one IPN POST and returns the body to answer PayPal with.
     *
     * PayPal resends a message until it gets HTTP 200, so messages that can never
     * succeed (duplicates, unknown invoices) are acknowledged with "OK" too. A
     * verification failure is answered with its message.
     */
    public function handle(array $postData): string
    {
        Logger::fine('IPN received: ' . json_encode($this->withoutPersonalData($postData)));
        try {
            $this->processTransaction($postData);
        } catch (IPNVerificationError $e) {
            return $e->getMessage();
        } catch (Exception\DuplicateTransaction | Exception\InvoiceNotFound $e) {
            Logger::warning('IPN ignored: ' . $e->getMessage());
        }

        return self::RESPONSE_OK;
    }

    /**
     * @throws IPNVerificationError
     * @throws Exception\ExceptionInterface
     */
    public function processTransaction(array $postData): void
    {
        $this->check($postData);
        $transaction = $this->addTransaction($postData);
        if ($transaction === null) {
            return; // a status this package does not track (Pending, Denied, ...)
        }

        $invoiceId = (int) $transaction->invoiceId;
        try {
            if (!$invoiceId) {
                throw new \UnexpectedValueException('IPN without invoice');
            }
            $invoice = new InvoiceTable($invoiceId);
        } catch (\Exception) {
            Logger::error(sprintf('Invoice not found: received "%d"', $invoiceId));
            throw new Exception\InvoiceNotFound($invoiceId);
        }

        if ($transaction->currency !== Env::currency()) {
            throw new Exception\BadTransactionCurrency((string) $transaction->currency, Env::currency());
        }

        if ($transaction->type === TransactionTable::TYPE_COMPLETED) {
            if (
                (float) $transaction->amount + 0.004 >= (float) $invoice->amount
                && $invoice->status !== InvoiceTable::STATUS_PAID
            ) {
                $invoice->markPaid();
                (new Subscription())->nextPeriodPaid($invoice);
            }
        } elseif ($transaction->type === TransactionTable::TYPE_REFUNDED) {
            $invoice->recalcRefund();
        }
    }

    /**
     * Asks PayPal whether it really sent this message.
     *
     * @throws Exception\HTTPError
     * @throws IPNVerificationError
     */
    public function check(array $postData): bool
    {
        $receiver = $this->config['receiverEmail'] ?? null;
        if ($receiver && strcasecmp((string) ($postData['receiver_email'] ?? ''), $receiver) !== 0) {
            throw new IPNVerificationError('IPN Verification error: unexpected receiver_email');
        }

        $response = $this->postToPayPal('cmd=_notify-validate&' . http_build_query($postData));
        if ($response === null) {
            throw new Exception\HTTPError('PayPal IPN verification request failed');
        }
        if (trim($response) === 'VERIFIED') {
            return true;
        }

        Logger::error('IPN verification failed: ' . $response);
        throw new IPNVerificationError('IPN Verification error: ' . trim($response));
    }

    /**
     * Normalised payment data of an IPN message.
     *
     * @return array{type: string, amount: float, currency: string, txnNumber: string, paymentFee: float,
     *     invoiceId: int|null}
     */
    public function getPaymentData(array $postData): array
    {
        return [
            'type' => (string) ($postData['payment_status'] ?? $postData['status'] ?? ''),
            'amount' => (float) ($postData['mc_gross'] ?? 0),
            'currency' => (string) ($postData['mc_currency'] ?? ''),
            'txnNumber' => (string) ($postData['txn_id'] ?? ''),
            'paymentFee' => (float) ($postData['mc_fee'] ?? 0),
            'invoiceId' => empty($postData['invoice']) ? null : (int) $postData['invoice'],
        ];
    }

    /**
     * Records a Completed or Refunded IPN once; returns null for other statuses.
     *
     * @throws Exception\DuplicateTransaction
     */
    public function addTransaction(array $postData): ?TransactionTable
    {
        $data = $this->getPaymentData($postData);
        if (!\in_array($data['type'], [TransactionTable::TYPE_COMPLETED, TransactionTable::TYPE_REFUNDED], true)) {
            return null;
        }

        $table = new TransactionTable();
        $duplicate = $table->findSimple([
            ['txnNumber', '=', $data['txnNumber']],
            ['invoiceId', $data['invoiceId'] ? '=' : 'IS', $data['invoiceId']],
            ['paymentMethod', '=', 'PayPal'],
            ['type', '=', $data['type']],
        ], 1)->current();
        if ($duplicate) {
            throw new Exception\DuplicateTransaction(sprintf(
                'Duplicate PayPal transaction %s for invoice %d',
                $data['txnNumber'],
                $data['invoiceId'] ?? 0
            ));
        }

        $table->create($data + ['paymentMethod' => 'PayPal']);

        return $table;
    }

    /**
     * Posts the verification request; returns PayPal's body, or null on a transport
     * error. Tests override this.
     */
    protected function postToPayPal(string $body): ?string
    {
        $curl = curl_init('https://ipnpb.' . str_replace('www.', '', $this->getPayPalURL()) . '/cgi-bin/webscr');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Connection: Close', 'User-Agent: codeit-payment-ipn'],
        ]);
        $response = curl_exec($curl);
        if ($response === false) {
            Logger::error('IPN verification cURL error: ' . curl_error($curl));

            return null;
        }

        return (string) $response;
    }

    /** IPN fields without payer name, email and address, for the log. */
    private function withoutPersonalData(array $postData): array
    {
        return array_diff_key($postData, array_flip([
            'first_name', 'last_name', 'payer_email', 'address_name', 'address_street', 'address_city',
            'address_state', 'address_zip', 'address_country', 'contact_phone', 'payer_business_name',
        ]));
    }
}
