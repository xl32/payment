<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Support;

use net\authorize\api\contract\v1 as AnetAPI;

/** Builds Authorize.Net SDK responses. */
final class AnetResponses
{
    public static function messages(string $resultCode = 'Ok', string $code = 'I00001', string $text = 'Successful.'): AnetAPI\MessagesType
    {
        $message = new AnetAPI\MessagesType\MessageAType();
        $message->setCode($code);
        $message->setText($text);
        $messages = new AnetAPI\MessagesType();
        $messages->setResultCode($resultCode);
        $messages->setMessage([$message]);

        return $messages;
    }

    public static function transaction(string $responseCode = '1', string $transId = '60001', ?string $error = null): AnetAPI\CreateTransactionResponse
    {
        $transaction = new AnetAPI\TransactionResponseType();
        $transaction->setResponseCode($responseCode);
        $transaction->setTransId($transId);
        $transaction->setAuthCode('AUTH1');
        if ($error !== null) {
            $item = new AnetAPI\TransactionResponseType\ErrorsAType\ErrorAType();
            $item->setErrorCode('2');
            $item->setErrorText($error);
            $transaction->setErrors([$item]);
        }

        $response = new AnetAPI\CreateTransactionResponse();
        $response->setMessages($responseCode === '1' || $responseCode === '4' ? self::messages() : self::messages('Error', 'E00027', 'The transaction was unsuccessful.'));
        $response->setTransactionResponse($transaction);

        return $response;
    }

    public static function customerProfile(string $id): AnetAPI\CreateCustomerProfileResponse
    {
        $response = new AnetAPI\CreateCustomerProfileResponse();
        $response->setMessages(self::messages());
        $response->setCustomerProfileId($id);

        return $response;
    }

    public static function paymentProfile(string $id, ?AnetAPI\MessagesType $messages = null): AnetAPI\CreateCustomerPaymentProfileResponse
    {
        $response = new AnetAPI\CreateCustomerPaymentProfileResponse();
        $response->setMessages($messages ?? self::messages());
        $response->setCustomerPaymentProfileId($id);

        return $response;
    }

    public static function error(string $class, string $code, string $text): AnetAPI\ANetApiResponseType
    {
        $response = new $class();
        $response->setMessages(self::messages('Error', $code, $text));

        return $response;
    }

    public static function ok(string $class): AnetAPI\ANetApiResponseType
    {
        $response = new $class();
        $response->setMessages(self::messages());

        return $response;
    }
}
