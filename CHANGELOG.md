# Changelog

## 2.0.0 - 2026-12-19

PHP 8.4+, Mezzio support, and tests. Upgrade notes: [UPGRADE.md](UPGRADE.md).

### Added

- Mezzio: `ConfigProvider` and a PSR-15 `Handler\PayPalIpnHandler`.
- One PSR-11 `ServiceFactory` for every service, and `GatewayInterface` resolved from
  the `gateway` setting.
- `Env` for settings: currency, site name, log file and clock, set from config. The
  1.x constants are still read.
- `SavedCardsTrait`, shared by the three saved-card gateways: `getCard()`, `hasCard()`,
  `deleteCard()`, `deleteCardsByUser()`.
- `InvoiceTable::markPaid()`, `refundableAmount()`, `assertRefundable()`,
  `recalcRefund()`.
- `IPN::handle()`, and the `receiverEmail` check.
- A unit and integration test suite on in-memory SQLite, run from the command line.
- PSR-12 checks, CI on PHP 8.4 to 8.6, and documentation with use cases.
- MIT license.

### Changed

- Gateways only charge and mark the invoice. `Subscription` alone moves the
  subscription's dates and status.
- Types on every method. `declare(strict_types=1)` in every file.
- eWay logging takes any PSR-3 logger.
- eWay refunds throw `NotImplemented`.
- `invoice.paidWithCardLast4Digits` is `char(4)` instead of `smallint zerofill`.

### Fixed

- `BankCard::luhnCheck()` accepted an empty or too short number.
- Mastercard 2-series cards (2221 to 2720) were rejected as unknown.
- Reloading a subscription with `setSubscriptionId()` counted its coupon as used again.
- A failed plan change restored a `coupon` column that does not exist, and did not
  restore the coupon, price or status.
- Database locks were held after an exception in `payForUnpaidInvoices()`,
  `SubscriptionTable::nextPeriod()` and saving a card.
- `nextPeriod()` used `Application\Lib\Time`, a class not in this package.
- `addDaysTill()` built an invalid date.
- Searching saved cards loaded only their ids, so expired cards were never deleted.
- `CouponTable` overrode `getUncached()` with an incompatible signature.
- PayPal IPN:
  - a status the module does not track crashed on null;
  - a second completed payment for an already paid invoice extended the subscription
    again;
  - an HTTP failure referenced a missing exception class;
  - verification ran with SSL peer verification off, and not on PayPal's IPN host
    `ipnpb.paypal.com`;
  - card and payer data were written to the log.
- eWay: transactions could not be recorded (`eWay` was missing from the
  `paymentMethod` enum) and were stored without the transaction id. Refund called the
  Authorize.Net SDK.
- Authorize.Net one-off charge: phone numbers kept their punctuation (`str_replace` was
  given a regular expression).
- PayPal vault: the card type was guessed from the first digit, so JCB and Diners
  cards were sent as Amex or Discover.

## 1.0.1

Laminas port of 0.4.

## 0.4.3 and earlier

Zend Framework 2 versions.
