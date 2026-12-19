<?php

declare(strict_types=1);

namespace CodeIT\Payment;

/**
 * Mezzio / laminas-config-aggregator entry point:
 *
 *     $aggregator = new ConfigAggregator([\CodeIT\Payment\ConfigProvider::class, ...]);
 */
final class ConfigProvider
{
    public function __invoke(): array
    {
        return ['dependencies' => $this->getDependencies()];
    }

    public function getDependencies(): array
    {
        return [
            'factories' => array_fill_keys([
                Gateway\PayPal\Auth::class,
                Gateway\PayPal\IPN::class,
                Gateway\PayPal\PayPalVault::class,
                Gateway\AuthorizeNet\CIM::class,
                Gateway\AuthorizeNet\CreditCard::class,
                Gateway\eWay\Token::class,
                Gateway\GatewayInterface::class,
                Subscriptions::class,
                Handler\PayPalIpnHandler::class,
            ], ServiceFactory::class),
        ];
    }
}
