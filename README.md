# codeit/payment

Subscriptions, invoices, coupons and card payments for **Laminas MVC** and **Mezzio**
applications built on [codeit/base](https://github.com/codeitua/base).

- **Subscriptions:** monthly or yearly plans, billed one period at a time, with
  upgrades, cancellation, free days and refunds.
- **Coupons:** percent or fixed-price discounts for the first N periods, usage
  limits, start and end dates, a form validator and ready-made price texts.
- **Gateways:**
  - Authorize.Net CIM (saved cards) and one-off card charges
  - eWay Rapid tokens
  - PayPal REST vault, with an IPN listener
  - your own gateway, through one interface
- **A daily cron** that bills due subscriptions, cancels overdue ones and cleans up.
- Card numbers are never stored: only the gateway token and the masked number.

PHP 8.4 or later. MIT licensed.

## Install

```bash
composer require codeit/payment
# plus the SDK of each gateway you use:
composer require authorizenet/authorizenet   # AuthorizeNet\CIM, AuthorizeNet\CreditCard
composer require eway/eway-rapid-php         # eWay\Token
composer require paypal/rest-api-sdk-php     # PayPal\PayPalVault
```

Create the tables from [`schema/mysql.sql`](schema/mysql.sql). You only need the
saved-card table (`authorizeNetCIM`, `eWayToken` or `PayPalVault`) of the gateway you use.

## Configure

Copy [`config/payment.php.dist`](config/payment.php.dist) to
`config/autoload/payment.local.php`, fill in the credentials of your gateway, and keep
that file out of version control.

```php
return [
    'Payment' => [
        'gateway' => 'AuthorizeNet\CIM',   // used by the cron and GatewayInterface
        'currency' => 'USD',
        'siteName' => 'Example',           // shown on invoices: "Example Subscription"
        'logFile' => 'data/log/payment.log', // null turns the log off
        'AuthorizeNet' => ['apiLoginId' => '...', 'transactionKey' => '...', 'sandbox' => true],
    ],
];
```

### Mezzio

Add the config provider and route the PayPal IPN handler, if you use PayPal:

```php
// config/config.php
$aggregator = new ConfigAggregator([
    \CodeIT\Payment\ConfigProvider::class,
    // ...
]);

// config/routes.php
$app->post('/payment/paypal/ipn', \CodeIT\Payment\Handler\PayPalIpnHandler::class, 'payment.paypal.ipn');
```

The handler needs a `Psr\Http\Message\ResponseFactoryInterface` service, which every
Mezzio skeleton provides. The models read the database through codeit/base, so register
your container once at bootstrap, as codeit/base requires:

```php
\CodeIT\Utils\Registry::set('sm', $container); // the container must provide 'dbAdapter'
```

### Laminas MVC

Add `'CodeIT\Payment'` to `config/modules.config.php` and install `laminas/laminas-mvc`.
The module registers the same services and the IPN route `/payment/PayPal/ipn`.
The `Payment` section may also stay in `application.config.php`, as 1.x required.

### Services

Every service is built from the `Payment` section. Fetch them from the container:

| Service | What it is |
|---|---|
| `Gateway\GatewayInterface` | the gateway named by `gateway` |
| `Gateway\AuthorizeNet\CIM`, `Gateway\AuthorizeNet\CreditCard` | Authorize.Net |
| `Gateway\eWay\Token` | eWay |
| `Gateway\PayPal\PayPalVault`, `Gateway\PayPal\IPN`, `Gateway\PayPal\Auth` | PayPal |
| `Subscriptions` | the cron jobs, using the configured gateway |
| `Handler\PayPalIpnHandler` | PSR-15 IPN endpoint |

## Use

```php
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Subscription;

$gateway = $container->get(GatewayInterface::class);

// save the card once (Authorize.Net CIM shown)
$gateway->createPaymentProfile($userId, $cardNumber, $month, $year, $cvv, $billingAddress);

// subscribe and charge the first month
$subscription = (new Subscription())
    ->forUser($userId)
    ->toPlan($planId)
    ->usingPaymentGateway($gateway)
    ->create()
    ->nextPeriod();
```

Every case, including coupons, the cron, PayPal IPN, upgrades, refunds, cancellation,
one-off charges, a custom gateway and error handling, is in
**[docs/use-cases.md](docs/use-cases.md)**.

## How billing works

```
create()        status new, period 0, paidUntil = now
nextPeriod()    period + 1, invoicedUntil + 1 period, invoice created and charged
  paid          paidUntil + 1 period, status ok
  pending       (PayPal) waits for IPN, which marks it paid and extends paidUntil
  failed        invoice fail, status overdue, exception rethrown
cron            bills status ok whose invoicedUntil passed,
                cancels new/ok/overdue unpaid for 2 weeks,
                deletes cancelled whose paidUntil passed
```

Gateways only charge cards and mark the invoice paid or pending; `Subscription` moves
the dates. A free period (100% coupon) is marked paid without calling the gateway.

## Settings without the container

All settings can also come from the legacy constants `PAYMENT_CURRENCY`, `SITE_NAME`,
`BASEDIR` (log in `BASEDIR/.log/payment.log`) and `TIME`, so 1.x applications keep
working. Without the container, set them directly:

```php
\CodeIT\Payment\Env::configure(['currency' => 'AUD', 'siteName' => 'Shop', 'logFile' => null]);
```

## Testing

```bash
composer test               # unit + integration
composer test:unit          # no database
composer test:integration   # in-memory SQLite, no server needed
composer cs                 # PSR-12
```

The integration tests run the real models on an in-memory SQLite database
([`tests/Support/schema.sqlite.sql`](tests/Support/schema.sqlite.sql)), with MySQL's
`GET_LOCK` emulated and the clock frozen with `Env::freezeTime()`. The gateway tests
replace only the network call of each SDK, so request building and response handling
are tested for real. To test your own code the same way, start from
`tests/Integration/DatabaseTestCase.php`.

## Upgrading

From 1.x or 0.x: see [UPGRADE.md](UPGRADE.md). Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## License

MIT © Alexander Gerasimov. See [LICENSE](LICENSE).
