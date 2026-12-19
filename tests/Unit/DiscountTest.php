<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Unit;

use CodeIT\Payment\Coupon\CouponInterface;
use CodeIT\Payment\Coupon\Discount;
use CodeIT\Payment\Model\SubscriptionPlanTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscountTest extends TestCase
{
    private function plan(float $price, string $period = 'month'): SubscriptionPlanTable
    {
        $plan = (new \ReflectionClass(SubscriptionPlanTable::class))->newInstanceWithoutConstructor();
        $plan->id = 1;
        $plan->price = (string) $price;
        $plan->period = $period;

        return $plan;
    }

    private function coupon(?array $discount): CouponInterface
    {
        $coupon = $this->createStub(CouponInterface::class);
        $coupon->method('getDiscount')->willReturn($discount);

        return $coupon;
    }

    private function discount(float $price, ?array $discount, string $period = 'month'): Discount
    {
        return (new Discount())
            ->setSubscriptionPlan($this->plan($price, $period))
            ->setCoupon($discount === null ? null : $this->coupon($discount));
    }

    /** @return iterable<string, array{float, array|null, int, float}> */
    public static function prices(): iterable
    {
        $half = ['periods' => 3, 'discount' => 50.0, 'discountType' => 'percent'];
        yield 'no coupon' => [10.0, null, 1, 10.0];
        yield 'percent in a discounted period' => [10.0, $half, 3, 5.0];
        yield 'percent after the discounted periods' => [10.0, $half, 4, 10.0];
        yield 'percent rounds to cents' => [9.99, ['periods' => 1, 'discount' => 33.0, 'discountType' => 'percent'], 1, 6.69];
        yield 'over 100 percent is free, not negative' => [10.0, ['periods' => 1, 'discount' => 150.0, 'discountType' => 'percent'], 1, 0.0];
        yield 'amount sets the price' => [10.0, ['periods' => 2, 'discount' => 4.0, 'discountType' => 'amount'], 2, 4.0];
        yield 'negative amount is free' => [10.0, ['periods' => 1, 'discount' => -1.0, 'discountType' => 'amount'], 1, 0.0];
    }

    #[DataProvider('prices')]
    public function testPriceForPeriod(float $price, ?array $discount, int $period, float $expected): void
    {
        self::assertSame($expected, $this->discount($price, $discount)->getPriceForPeriod($period));
    }

    public function testCouponWithoutDiscountOnThePlanCostsTheFullPrice(): void
    {
        $calculator = (new Discount())->setSubscriptionPlan($this->plan(10.0))->setCoupon($this->coupon(null));

        self::assertSame(10.0, $calculator->getPriceForPeriod(1));
        self::assertSame('$10.00/month', $calculator->getPriceText());
    }

    /** @return iterable<string, array{float, array|null, string, string, string}> */
    public static function texts(): iterable
    {
        yield 'no discount' => [10.0, null, 'month', '$10.00/month', '$10.00/month'];
        yield 'three discounted months' => [
            10.0,
            ['periods' => 3, 'discount' => 5.0, 'discountType' => 'amount'],
            'month',
            '$5.00 for three months, then $10.00/month',
            '$5.00 a Month For The First Three Months',
        ];
        yield 'free first year' => [
            110.0,
            ['periods' => 1, 'discount' => 100.0, 'discountType' => 'percent'],
            'year',
            'Free for first year, then $110.00/year',
            'Free For The First Year',
        ];
        yield 'beyond twelve periods' => [
            10.0,
            ['periods' => 18, 'discount' => 50.0, 'discountType' => 'percent'],
            'month',
            '$5.00 for 18 months, then $10.00/month',
            '$5.00 a Month For The First 18 Months',
        ];
    }

    #[DataProvider('texts')]
    public function testPriceTexts(float $price, ?array $discount, string $period, string $long, string $short): void
    {
        $calculator = $this->discount($price, $discount, $period);

        self::assertSame($long, $calculator->getPriceText());
        self::assertSame($short, $calculator->getPriceTextShort());
    }

    public function testPlanIsRequired(): void
    {
        $this->expectException(\LogicException::class);
        (new Discount())->getPriceForPeriod(1);
    }
}
