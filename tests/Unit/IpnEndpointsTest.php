<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\Controller\PayPal as PayPalController;
use CodeIT\Payment\Gateway\Exception\HTTPError;
use CodeIT\Payment\Gateway\PayPal\Exception\IPNVerificationError;
use CodeIT\Payment\Gateway\PayPal\IPN;
use CodeIT\Payment\Handler\PayPalIpnHandler;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Http\Request;
use Laminas\Stdlib\Parameters;
use PHPUnit\Framework\TestCase;

final class IpnEndpointsTest extends TestCase
{
    /** An IPN that records what it was given instead of touching PayPal or a database. */
    private function ipn(string $answer = IPN::RESPONSE_OK): IPN
    {
        return new class ($answer) extends IPN {
            public array $received = [];

            public function __construct(private string $answer)
            {
            }

            public function handle(array $postData): string
            {
                $this->received = $postData;

                return $this->answer;
            }
        };
    }

    public function testMezzioHandlerAnswersWithIpnResult(): void
    {
        $ipn = $this->ipn();
        $request = (new ServerRequest([], [], '/payment/paypal/ipn', 'POST'))->withParsedBody(['txn_id' => 'T1']);

        $response = (new PayPalIpnHandler($ipn, new ResponseFactory()))->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('OK', (string) $response->getBody());
        self::assertSame(['txn_id' => 'T1'], $ipn->received);
    }

    public function testMezzioHandlerToleratesAMissingBody(): void
    {
        $ipn = $this->ipn('IPN Verification error: INVALID');

        $response = (new PayPalIpnHandler($ipn, new ResponseFactory()))->handle(new ServerRequest());

        self::assertSame('IPN Verification error: INVALID', (string) $response->getBody());
        self::assertSame([], $ipn->received);
    }

    public function testMvcControllerAnswersWithIpnResult(): void
    {
        $ipn = $this->ipn();
        $controller = new PayPalController($ipn);
        $request = new Request();
        $request->setPost(new Parameters(['txn_id' => 'T2']));
        (fn () => $this->request = $request)->call($controller);

        $response = $controller->ipnAction();

        self::assertSame('OK', $response->getContent());
        self::assertSame(['txn_id' => 'T2'], $ipn->received);
    }

    public function testPaymentDataParsing(): void
    {
        self::assertSame([
            'type' => 'Refunded',
            'amount' => -4.5,
            'currency' => 'USD',
            'txnNumber' => 'R1',
            'paymentFee' => 0.0,
            'invoiceId' => null,
        ], (new IPN())->getPaymentData(['status' => 'Refunded', 'mc_gross' => '-4.50', 'mc_currency' => 'USD', 'txn_id' => 'R1']));
    }

    public function testVerificationEndpoint(): void
    {
        self::assertSame('www.paypal.com', (new IPN())->getPayPalURL());
        self::assertSame('www.sandbox.paypal.com', (new IPN())->setConfig(['mode' => 'sandbox'])->getPayPalURL());
    }

    public function testTransportFailureAndRejection(): void
    {
        $ipn = new class extends IPN {
            public ?string $answer = null;

            protected function postToPayPal(string $body): ?string
            {
                return $this->answer;
            }
        };

        try {
            $ipn->check(['txn_id' => 'T']);
            self::fail('expected HTTPError');
        } catch (HTTPError) {
        }

        $ipn->answer = 'INVALID';
        $this->expectException(IPNVerificationError::class);
        $ipn->check(['txn_id' => 'T']);
    }
}
