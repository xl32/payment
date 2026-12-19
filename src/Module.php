<?php

declare(strict_types=1);

namespace CodeIT\Payment;

/**
 * Laminas MVC module: add 'CodeIT\Payment' to the application's modules. Registers
 * the services and the PayPal IPN route /payment/PayPal/ipn (needs laminas/laminas-mvc).
 */
final class Module
{
    public function getConfig(): array
    {
        return [
            'router' => [
                'routes' => [
                    'paymentPayPalIPN' => [
                        'type' => 'segment',
                        'options' => [
                            'route' => '/payment/PayPal[/:action]',
                            'defaults' => ['controller' => Controller\PayPal::class, 'action' => 'ipn'],
                        ],
                    ],
                ],
            ],
            'controllers' => ['factories' => [Controller\PayPal::class => ServiceFactory::class]],
            'service_manager' => (new ConfigProvider())->getDependencies(),
        ];
    }
}
