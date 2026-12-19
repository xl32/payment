<?php

declare(strict_types=1);

namespace CodeIT\Payment;

use CodeIT\Payment\Gateway\AuthorizeNet;
use CodeIT\Payment\Gateway\eWay;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Gateway\PayPal;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;

/**
 * Builds every service of the package from the 'Payment' config section. Works with
 * any PSR-11 container: laminas-servicemanager (MVC and Mezzio) or another one.
 *
 * The section is read from the 'config' service (Mezzio, and MVC module config),
 * falling back to 'ApplicationConfig' (MVC applications that keep it in
 * application.config.php, as 1.x required).
 */
final class ServiceFactory
{
    public function __invoke(ContainerInterface $container, string $requestedName): object
    {
        $config = self::config($container);
        Env::configure(array_intersect_key($config, array_flip(['currency', 'siteName', 'logFile'])));

        return match ($requestedName) {
            PayPal\Auth::class => (new PayPal\Auth())->setConfig($config['PayPal'] ?? []),
            PayPal\IPN::class => (new PayPal\IPN())->setConfig($config['PayPal'] ?? []),
            PayPal\PayPalVault::class => (new PayPal\PayPalVault())->setAuth($container->get(PayPal\Auth::class)),
            AuthorizeNet\CIM::class => (new AuthorizeNet\CIM())->setConfig($config['AuthorizeNet'] ?? []),
            AuthorizeNet\CreditCard::class => (new AuthorizeNet\CreditCard())->setConfig($config['AuthorizeNet'] ?? []),
            eWay\Token::class => (new eWay\Token())->setConfig($config['eWay'] ?? []),
            GatewayInterface::class => $container->get(self::gatewayClass($config)),
            Subscriptions::class => (new Subscriptions())->setGateway($container->get(GatewayInterface::class)),
            Handler\PayPalIpnHandler::class => new Handler\PayPalIpnHandler(
                $container->get(PayPal\IPN::class),
                $container->get(ResponseFactoryInterface::class)
            ),
            Controller\PayPal::class => new Controller\PayPal($container->get(PayPal\IPN::class)),
            default => throw new \InvalidArgumentException("Unknown payment service $requestedName"),
        };
    }

    public static function config(ContainerInterface $container): array
    {
        foreach (['config', 'ApplicationConfig'] as $name) {
            if ($container->has($name)) {
                $config = $container->get($name);
                if (isset($config['Payment'])) {
                    return $config['Payment'];
                }
            }
        }

        return [];
    }

    /** 'gateway' => 'AuthorizeNet\CIM' (relative to CodeIT\Payment\Gateway) or a class name. */
    private static function gatewayClass(array $config): string
    {
        $name = $config['gateway'] ?? 'PayPal\PayPalVault';
        $class = class_exists($name) ? $name : 'CodeIT\Payment\Gateway\\' . ltrim($name, '\\');
        if (!is_subclass_of($class, GatewayInterface::class)) {
            throw new \InvalidArgumentException("Payment gateway $name does not implement GatewayInterface");
        }

        return $class;
    }
}
