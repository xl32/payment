<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\ConfigProvider;
use CodeIT\Payment\Controller\PayPal as PayPalController;
use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\AuthorizeNet\CIM;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Gateway\PayPal\IPN;
use CodeIT\Payment\Gateway\PayPal\PayPalVault;
use CodeIT\Payment\Handler\PayPalIpnHandler;
use CodeIT\Payment\Module;
use CodeIT\Payment\ServiceFactory;
use CodeIT\Payment\Subscriptions;
use Laminas\Diactoros\ResponseFactory;
use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;

final class WiringTest extends TestCase
{
    private const PAYMENT = [
        'gateway' => 'AuthorizeNet\CIM',
        'currency' => 'CAD',
        'siteName' => 'Shop',
        'logFile' => null,
        'PayPal' => ['clientId' => 'id', 'clientSecret' => 'secret', 'mode' => 'sandbox'],
        'AuthorizeNet' => ['apiLoginId' => 'login', 'transactionKey' => 'key', 'sandbox' => true],
        'eWay' => ['apiKey' => 'k', 'apiPassword' => 'p'],
    ];

    protected function tearDown(): void
    {
        Env::reset();
    }

    private function mezzioContainer(array $payment = self::PAYMENT): ServiceManager
    {
        $dependencies = (new ConfigProvider())()['dependencies'];
        $dependencies['services']['config'] = ['Payment' => $payment];
        $dependencies['invokables'][ResponseFactoryInterface::class] = ResponseFactory::class;

        return new ServiceManager($dependencies);
    }

    public function testMezzioContainerBuildsEveryService(): void
    {
        $container = $this->mezzioContainer();

        foreach ((new ConfigProvider())->getDependencies()['factories'] as $name => $factory) {
            self::assertSame(ServiceFactory::class, $factory);
            self::assertIsObject($container->get($name), $name);
        }
        self::assertInstanceOf(CIM::class, $container->get(GatewayInterface::class));
        self::assertInstanceOf(PayPalIpnHandler::class, $container->get(PayPalIpnHandler::class));
        self::assertSame(['CAD', 'Shop'], [Env::currency(), Env::siteName()]);
    }

    public function testGatewayDefaultsToPayPalVaultAndAcceptsAClassName(): void
    {
        $payment = self::PAYMENT;
        unset($payment['gateway']);
        self::assertInstanceOf(PayPalVault::class, $this->mezzioContainer($payment)->get(GatewayInterface::class));

        $payment['gateway'] = CIM::class;
        self::assertInstanceOf(CIM::class, $this->mezzioContainer($payment)->get(GatewayInterface::class));
    }

    public function testGatewayMustImplementTheInterface(): void
    {
        $this->expectException(\Throwable::class);
        $this->mezzioContainer(['gateway' => \stdClass::class] + self::PAYMENT)->get(Subscriptions::class);
    }

    public function testLaminasMvcModuleWithLegacyApplicationConfig(): void
    {
        $config = (new Module())->getConfig();
        $services = $config['service_manager'];
        $services['services']['ApplicationConfig'] = ['Payment' => self::PAYMENT];
        $container = new ServiceManager($services);

        self::assertInstanceOf(CIM::class, $container->get(GatewayInterface::class));
        self::assertSame(ServiceFactory::class, $config['controllers']['factories'][PayPalController::class]);
        self::assertSame('/payment/PayPal[/:action]', $config['router']['routes']['paymentPayPalIPN']['options']['route']);
        self::assertInstanceOf(PayPalController::class, (new ServiceFactory())($container, PayPalController::class));
    }

    public function testUnknownServiceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ServiceFactory())(new ServiceManager(), 'Nope');
    }

    public function testMissingConfigYieldsEmptySection(): void
    {
        self::assertSame([], ServiceFactory::config(new ServiceManager()));
        self::assertInstanceOf(IPN::class, (new ServiceFactory())(new ServiceManager(), IPN::class));
    }
}
