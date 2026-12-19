<?php

declare(strict_types=1);

namespace CodeIT\Payment\Handler;

use CodeIT\Payment\Gateway\PayPal\IPN;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 PayPal IPN endpoint for Mezzio and other PSR-15 applications:
 *
 *     $app->post('/payment/paypal/ipn', \CodeIT\Payment\Handler\PayPalIpnHandler::class);
 *
 * Exclude the route from CSRF protection: PayPal posts it.
 */
final class PayPalIpnHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly IPN $ipn,
        private readonly ResponseFactoryInterface $responseFactory
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        $response = $this->responseFactory->createResponse(200)->withHeader('Content-Type', 'text/plain');
        $response->getBody()->write($this->ipn->handle(\is_array($body) ? $body : []));

        return $response;
    }
}
