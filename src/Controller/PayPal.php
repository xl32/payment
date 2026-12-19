<?php

declare(strict_types=1);

namespace CodeIT\Payment\Controller;

use CodeIT\Payment\Gateway\PayPal\IPN;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;

/**
 * Laminas MVC PayPal IPN endpoint, routed by CodeIT\Payment\Module (needs
 * laminas/laminas-mvc). Mezzio applications use Handler\PayPalIpnHandler.
 */
class PayPal extends AbstractActionController
{
    public function __construct(private readonly IPN $ipn)
    {
    }

    public function ipnAction(): Response
    {
        $response = new Response();
        $response->getHeaders()->addHeaderLine('Content-Type', 'text/plain');
        $response->setContent($this->ipn->handle($this->getRequest()->getPost()->toArray()));

        return $response;
    }
}
