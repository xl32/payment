# Upgrading to 2.0

2.0 needs PHP 8.4 or later and codeit/base ^2.2 (laminas-db 2.x).

## 1. Database

Back up first, then run [`schema/UPGRADE-2.0.sql`](schema/UPGRADE-2.0.sql):

- `transaction.paymentMethod` gains `eWay`. In 1.x, eWay transactions could not be
  recorded.
- `invoice.paidWithCardLast4Digits` becomes `char(4)`.

If you start from 0.x, compare your tables with [`schema/mysql.sql`](schema/mysql.sql):
`couponPrice` and the saved-card tables `authorizeNetCIM`, `eWayToken` and
`PayPalVault` may be missing.

## 2. Configuration

- The package no longer ships `config/payment.php`. Copy
  [`config/payment.php.dist`](config/payment.php.dist) to
  `config/autoload/payment.local.php`.
- The `Payment` section is read from the merged `config`. A `Payment` section in
  `application.config.php` (the 1.x place) still works.
- New keys:
  - `gateway`: the gateway used by `GatewayInterface` and the cron.
  - `currency`, `siteName`, `logFile`.
  - `PayPal.receiverEmail`.
  - `eWay.logger` (any PSR-3 logger; replaces the laminas-log writer).
- The constants `PAYMENT_CURRENCY`, `SITE_NAME`, `BASEDIR` and `TIME` are still
  honoured when those keys are not set.

## 3. Mezzio

New in 2.0: add `CodeIT\Payment\ConfigProvider` and route
`CodeIT\Payment\Handler\PayPalIpnHandler` (see the README). Laminas MVC applications
keep the `CodeIT\Payment` module, with the same route.

## 4. Code

| 1.x | 2.0 |
|---|---|
| a gateway's `pay()` also moved the subscription's dates | `pay()` only charges and marks the invoice; `Subscription::nextPeriod()` does the rest. Custom gateways must not call `nextPeriodPaid()`/`nextPeriodUnpaid()` themselves. |
| `GatewayInterface::pay($invoice)`, `refund($invoice, $amount)` | `pay(InvoiceTable): void`, `refund(InvoiceTable, float): void`: add the types to custom gateways |
| eWay `refund()` was a broken copy of the Authorize.Net code | throws `NotImplemented` |
| the MVC IPN action echoed and called `die` | `IPN::handle(array $post): string` returns the reply. The MVC action and the PSR-15 handler send it. |
| `CouponInterface::getDiscount($planId = null, $id = false)` | `getDiscount(?int $planId = null, ?int $id = null): ?array`; `used(): void` |
| `SubscriptionPlanTable::getPrice()` returned a string | returns `float` |
| untyped methods | parameter and return types everywhere: subclasses must match |
| `setCIMTable()`, `setPayPalVaultTable()`, `setTokenTable()` and their getters | `setCardTable()` / `getCardTable()` (old names deprecated, still work) |
| `Subscriptions::setPayPalVault()` | `setGateway()` (old name deprecated, still works) |
| `PayPalVault::luhnCheck()` | `BankCard::luhnCheck()` (old name deprecated, still works) |
| exceptions without a common base | all gateway exceptions extend `GatewayException` and implement `ExceptionInterface`, as before; coupon exceptions extend `CouponException` |

Exception class names and namespaces, including
`Gateway\PayPal\Exception\IPNVerificationError`, are unchanged.

## 5. Behaviour you may notice

- Bugs fixed in 2.0 change some outcomes. For example, reloading a subscription no
  longer counts its coupon again, and a second IPN payment for a paid invoice no longer
  extends the subscription. See the [CHANGELOG](CHANGELOG.md).
- The IPN is verified with SSL peer verification on, at `ipnpb.paypal.com`. Make sure
  your server's CA bundle is current.
- The log no longer contains card or payer details.
