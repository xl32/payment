# Use cases

Each case is complete: the code shown works as written. `$container` is your PSR-11
container (see the README for setup) and `$userId` the signed-in user.

1. [Monthly plan paid by a saved card](#1-monthly-plan-paid-by-a-saved-card)
2. [Signup with a coupon code](#2-signup-with-a-coupon-code)
3. [Showing the price](#3-showing-the-price)
4. [The daily cron](#4-the-daily-cron)
5. [PayPal: vault and IPN](#5-paypal-vault-and-ipn)
6. [Upgrade, downgrade or change coupon](#6-upgrade-downgrade-or-change-coupon)
7. [Payment failed: retry the unpaid invoices](#7-payment-failed-retry-the-unpaid-invoices)
8. [Refund](#8-refund)
9. [Cancel](#9-cancel)
10. [Free days and promotions](#10-free-days-and-promotions)
11. [One-off charge without a subscription](#11-one-off-charge-without-a-subscription)
12. [eWay](#12-eway)
13. [Replacing or deleting a saved card](#13-replacing-or-deleting-a-saved-card)
14. [Your own gateway](#14-your-own-gateway)
15. [Handling errors](#15-handling-errors)
16. [Testing your application](#16-testing-your-application)

## 1. Monthly plan paid by a saved card

Plans are rows of `subscriptionPlan`:

```sql
INSERT INTO subscriptionPlan (id, typeId, price, period) VALUES (1, 1, 9.99, 'month'), (2, 1, 99.00, 'year');
```

Save the card, then subscribe. Authorize.Net CIM:

```php
use CodeIT\Payment\Gateway\AuthorizeNet\CIM;
use CodeIT\Payment\Subscription;
use net\authorize\api\contract\v1\CustomerAddressType;

$cim = $container->get(CIM::class);

$address = new CustomerAddressType();
$address->setFirstName('Ann');
$address->setLastName('Lee');
$address->setAddress('1 Main St');
$address->setCity('Austin');
$address->setState('TX');
$address->setZip('73301');

// month and year as entered: '06' or 6, 2030 or 30
$cim->createPaymentProfile($userId, $post['card'], $post['month'], $post['year'], $post['cvv'], $address);

$subscription = (new Subscription())
    ->forUser($userId)
    ->toPlan(1)
    ->usingPaymentGateway($cim)
    ->create()        // status new, nothing charged yet
    ->nextPeriod();   // invoice for period 1, charged now

$subscription->getSubscriptionId(); // keep it with the user
```

When `nextPeriod()` returns, the invoice is `paid`, the subscription is `ok`, and
`paidUntil` is one month ahead. Check access with `paidUntil`:

```php
$hasAccess = (int) (new \CodeIT\Payment\Model\SubscriptionTable($subscriptionId))->paidUntil > time();
```

## 2. Signup with a coupon code

A coupon is a `coupon` row and one `couponPrice` row per plan it discounts:

```sql
-- SPRING: 50% off the first 3 months of plan 1, 100 uses, during April
INSERT INTO coupon (id, name, title, description, start, end, times)
    VALUES (1, 'SPRING', 'Spring sale', '50% off for three months', 1775001600, 1777593600, 100);
INSERT INTO couponPrice (couponId, planId, periods, discount, discountType) VALUES (1, 1, 3, 50, 'percent');

-- WELCOME: the first year of plan 2 for $49 flat
INSERT INTO coupon (id, name, description) VALUES (2, 'WELCOME', 'First year for $49');
INSERT INTO couponPrice (couponId, planId, periods, discount, discountType) VALUES (2, 2, 1, 49, 'amount');
```

`percent` takes that percentage off; `amount` *sets* the price of the discounted periods.

Validate the code in the signup form, then subscribe with it:

```php
use CodeIT\Payment\Coupon\Model\CouponTable;
use CodeIT\Payment\Form\Validator\Coupon as CouponValidator;

$inputFilter->add([
    'name' => 'coupon',
    'required' => false,
    'validators' => [new CouponValidator()], // exists, started, not ended, under its limit
]);

// after $form->isValid()
$coupon = null;
if ($data['coupon'] !== '') {
    $coupon = new CouponTable();
    $coupon->setByName($data['coupon']);
}

(new Subscription())
    ->forUser($userId)
    ->toPlan(1)
    ->withCoupon($coupon)
    ->usingPaymentGateway($cim)
    ->create()      // counts one use of the coupon
    ->nextPeriod(); // charges $4.99; periods 4 onwards cost $9.99
```

A coupon with a 100% discount makes the period free: the invoice is marked paid
without calling the gateway, so no card is needed for a free trial.

## 3. Showing the price

```php
use CodeIT\Payment\Coupon\Discount;
use CodeIT\Payment\Model\SubscriptionPlanTable;

$discount = (new Discount())
    ->setSubscriptionPlan(new SubscriptionPlanTable(1))
    ->setCoupon($coupon); // or null

$discount->getPriceForPeriod(1);  // 4.99
$discount->getPriceText();        // "$4.99 for three months, then $9.99/month"
$discount->getPriceTextShort();   // "$4.99 a Month For The First Three Months"
```

A free first year reads "Free for first year, then $99.00/year" and
"Free For The First Year". Without a coupon both read "$9.99/month".

## 4. The daily cron

```php
// bin/payment-cron.php, run once a day
$subscriptions = $container->get(\CodeIT\Payment\Subscriptions::class);
$subscriptions->nextPeriods();            // bill every ok subscription whose period ended
$subscriptions->overdueSubscriptions();   // cancel those unpaid for two weeks
$subscriptions->cancelledSubscriptions(); // delete cancelled ones whose paid time is over
```

One failing card does not stop the run: the subscription turns `overdue`, the error is
logged, and the next one is billed. An overdue subscription becomes `ok` again as soon
as an invoice of it is paid (see case 7).

## 5. PayPal: vault and IPN

PayPal confirms sales asynchronously, so a PayPal charge leaves the invoice `pending`.
The IPN listener marks it paid and extends the subscription when PayPal's notification
arrives.

1. Route the listener. Mezzio:
   `$app->post('/payment/paypal/ipn', PayPalIpnHandler::class);`.
   Laminas MVC: the module routes `/payment/PayPal/ipn`.
2. In PayPal, set the IPN URL to that address.
3. Exclude the route from CSRF and authentication middleware.
4. Set `'receiverEmail'` in the `PayPal` config, so that notifications for any other
   PayPal account are refused.

```php
use CodeIT\Payment\Gateway\PayPal\PayPalVault;
use PayPal\Api\Address;

$vault = $container->get(PayPalVault::class);
$vault->create($userId, $card, 6, 2030, '123', 'Ann', 'Lee',
    (new Address())->setLine1('1 Main St')->setCity('Austin')->setState('TX')
        ->setPostalCode('73301')->setCountryCode('US'));

$subscription = (new Subscription())->forUser($userId)->toPlan(1)
    ->usingPaymentGateway($vault)->create()->nextPeriod();
// invoice pending, subscription still new, until the IPN arrives
```

Each IPN is first checked with PayPal (`cmd=_notify-validate`) and then recorded once
per `txn_id`, so a repeated notification is harmless:

| IPN `payment_status` | Effect |
|---|---|
| `Completed`, amount at least the invoice amount | invoice paid, subscription extended |
| `Refunded` (negative amount) | invoice refund recalculated |
| anything else | ignored |

Duplicates and unknown invoices are acknowledged with `OK` (PayPal would otherwise
resend them forever). A currency other than `currency` raises
`BadTransactionCurrency`.

## 6. Upgrade, downgrade or change coupon

```php
$subscription = (new Subscription())
    ->setSubscriptionId($subscriptionId)
    ->usingPaymentGateway($cim);

$subscription->changePlan(2); // monthly -> yearly
```

When the plan really changes, any unpaid invoices are paid first, the old period is
closed, and the first period of the new plan is invoiced and charged at once. If a
charge fails, everything is restored (plan, price, coupon, dates, status), the new
invoice is deleted, and the exception is rethrown. Nothing is prorated: refund the
unused part yourself if you want to (case 8).

To change the coupon only, keep the plan:

```php
$coupon = new CouponTable();
$coupon->setByName('LOYAL');
$subscription->withCoupon($coupon)->changePlan($subscription->getPlan()->id);
// ->withCoupon(null) removes the coupon
```

The new coupon counts one use. Reloading a subscription with `setSubscriptionId()` never
counts its stored coupon again.

## 7. Payment failed: retry the unpaid invoices

After the user updates their card:

```php
$cim->createPaymentProfile($userId, $card, $month, $year, $cvv, $address);

(new Subscription())
    ->setSubscriptionId($subscriptionId)
    ->usingPaymentGateway($cim)
    ->payForUnpaidInvoices(); // charges every new or failed invoice; ok again once paid
```

## 8. Refund

```php
$subscription = (new Subscription())->setSubscriptionId($id)->usingPaymentGateway($cim);

$subscription->getMaxRefund(); // refundable amount of invoices paid in the last 190 days
$subscription->refund(15.00);  // takes it from the newest invoices first
```

Each invoice becomes `partialRefund` or `fullRefund`, with the refunded amount in
`refund`, and every refund is a negative row in `transaction`.

| Gateway | Refunds |
|---|---|
| Authorize.Net CIM | settled payments are refunded; an unsettled one is voided when the full amount is asked |
| PayPal vault | the sale is refunded; recorded when PayPal's IPN arrives |
| eWay, Authorize.Net one-off | not supported: `NotImplemented`. Use the merchant interface. |

If not all of the amount could be refunded, `InsufficientAmountToRefund` says how much
is left.

## 9. Cancel

```php
(new Subscription())->setSubscriptionId($id)->cancel();
```

Renewal stops. The user keeps access until `paidUntil`, and the cron deletes the
subscription after that. A subscription with no paid time left is deleted at once.

## 10. Free days and promotions

```php
$subscription = (new Subscription())->setSubscriptionId($id);
$subscription->addDays(14);                              // two weeks on top of what is paid
$subscription->addDaysTill(strtotime('2027-01-01'));     // paid and invoiced until a date
```

## 11. One-off charge without a subscription

```php
use CodeIT\Payment\Gateway\AuthorizeNet\CreditCard;
use CodeIT\Payment\Invoice\Model\InvoiceTable;

$invoice = new InvoiceTable();
$invoice->create(['userId' => $userId, 'amount' => 42.50, 'description' => 'Order 1001']);

$container->get(CreditCard::class)
    ->setCreditCard($post['card'], $post['month'], $post['year'], $post['cvv'])
    ->setBillingAddress('Ann', 'Lee', '', '1 Main St', 'Austin', '73301', 'TX', 'US', '512 555 0100')
    ->setCustomerIPAddress($_SERVER['REMOTE_ADDR'])
    ->pay($invoice);

$invoice->status;                   // 'paid'
$invoice->paidWithCardLast4Digits;  // '1111'
```

The card is not saved.

## 12. eWay

```php
use CodeIT\Payment\Gateway\eWay\Token;

$token = $container->get(Token::class);
$token->create($userId, $card, 6, 2030, '123', [
    'firstName' => 'Ann', 'lastName' => 'Lee', 'address' => '1 George St',
    'city' => 'Sydney', 'state' => 'NSW', 'zip' => '2000', 'country' => 'AU',
]);

(new Subscription())->forUser($userId)->toPlan(1)->usingPaymentGateway($token)->create()->nextPeriod();
```

Set `'currency' => 'AUD'`. eWay error codes map to exceptions: V6111 to
`AuthenticationFailed`, card errors (V6040, V61xx) to `BadCreditCardNumber`, anything
else to `TransactionDeclined`. Pass a PSR-3 logger as `'logger'` in the `eWay` config
to log SDK traffic.

## 13. Replacing or deleting a saved card

Each user has one saved card per gateway: saving a new card replaces the old one.

```php
$cim->hasCard($userId);
$cim->getCard($userId)->cardNumber;   // '************1111', also cardType, cardExpireMonth/Year
$cim->deleteCard($userId);            // removed at the gateway and locally
$cim->deleteCardsByUser($userId);     // when deleting an account; errors are only logged
```

Expired cards are removed automatically the next time cards are searched.

## 14. Your own gateway

Implement `GatewayInterface`: charge the invoice, record the transaction, and mark the
invoice paid (or `pending`, if you confirm it later). Leave the subscription alone:
`Subscription` updates it from the invoice status.

```php
use CodeIT\Payment\Gateway\Exception\TransactionDeclined;
use CodeIT\Payment\Gateway\GatewayInterface;
use CodeIT\Payment\Invoice\Model\InvoiceTable;
use CodeIT\Payment\Model\TransactionTable;

final class StripeGateway implements GatewayInterface
{
    public function __construct(private \Stripe\StripeClient $stripe) {}

    public function pay(InvoiceTable $invoice): void
    {
        $intent = $this->stripe->paymentIntents->create([
            'amount' => (int) round($invoice->amount * 100),
            'currency' => 'usd',
            'customer' => $this->customerOf((int) $invoice->userId),
            'off_session' => true,
            'confirm' => true,
        ]);
        if ($intent->status !== 'succeeded') {
            throw new TransactionDeclined($intent->status);
        }

        (new TransactionTable())->create([
            'invoiceId' => $invoice->getId(),
            'paymentMethod' => 'Stripe', // add it to the transaction.paymentMethod enum
            'txnNumber' => $intent->id,
            'amount' => (float) $invoice->amount,
        ]);
        $invoice->markPaid();
    }

    public function refund(InvoiceTable $invoice, float $refundAmount): void
    {
        $invoice->assertRefundable($refundAmount);
        // ... refund at Stripe, record a negative 'Refunded' transaction, then:
        $invoice->recalcRefund();
    }
}
```

Use it as `'gateway' => StripeGateway::class` (registered in your container), or pass
it to `usingPaymentGateway()`.

## 15. Handling errors

All gateway errors implement `CodeIT\Payment\Gateway\Exception\ExceptionInterface`:

| Exception | When |
|---|---|
| `BadCreditCardNumber` | fails the Luhn check or is rejected by the gateway |
| `TransactionDeclined` | declined; the message carries the gateway code |
| `AuthenticationFailed` | wrong API credentials |
| `NotConfigured` | credentials missing from config |
| `NoCreditCardsFound` | the user has no saved card |
| `DuplicateTransaction` | the gateway saw this charge already |
| `InsufficientAmountToRefund` | more asked than is refundable |
| `HTTPError` | the gateway did not answer |
| `NotImplemented` | the gateway cannot do it (eWay refunds) |
| `PayPal\Exception\IPNVerificationError` | an IPN PayPal did not confirm |

```php
use CodeIT\Payment\Gateway\Exception;

try {
    $subscription->nextPeriod();
} catch (Exception\BadCreditCardNumber | Exception\NoCreditCardsFound) {
    // ask for a new card, then payForUnpaidInvoices()
} catch (Exception\TransactionDeclined $e) {
    // tell the user; the subscription is overdue
} catch (Exception\ExceptionInterface $e) {
    // log and show a generic error
}
```

Coupon errors (`NoSuchCouponCodeFound`, `CouponCodeExpired`, `CouponCodeLimitExceeded`)
extend `Coupon\Exception\CouponException`. Messages go through gettext, so they can be
translated.

## 16. Testing your application

Use the package's test helpers. They give you an in-memory SQLite database with the
payment schema and a frozen clock:

```php
use CodeIT\Payment\Env;
use CodeIT\PaymentTest\Support\Database;
use CodeIT\PaymentTest\Support\FakeGateway;

Database::create();                 // registers 'sm' -> 'dbAdapter'
Env::freezeTime(strtotime('2026-01-15'));

$gateway = new FakeGateway();       // APPROVE, DECLINE or PENDING
$subscription = (new Subscription())->forUser(1)->toPlan($planId)->usingPaymentGateway($gateway)->create()->nextPeriod();

Env::freezeTime(strtotime('2026-02-16'));
(new Subscriptions())->setGateway($gateway)->nextPeriods(); // the second month
```

The helpers live in `tests/`, which Composer does not install, so copy the ones you need
into your own tests.
