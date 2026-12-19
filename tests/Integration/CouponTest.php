<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Coupon\Exception\NoSuchCouponCodeFound;
use CodeIT\Payment\Coupon\Model\CouponTable;
use CodeIT\Payment\Form\Validator\Coupon as CouponValidator;

final class CouponTest extends DatabaseTestCase
{
    public function testSetByNameLoadsTheCouponAndItsDates(): void
    {
        $planId = $this->plan();
        $this->coupon($planId, 25, 'percent', 3, ['name' => 'SPRING', 'start' => self::NOW, 'end' => self::NOW + 30 * self::DAY]);

        $coupon = new CouponTable();
        $coupon->setByName('SPRING');

        self::assertSame('SPRING', $coupon->name);
        self::assertSame(['15', '01', '2026'], [$coupon->startDay, $coupon->startMonth, $coupon->startYear]);
        self::assertSame('14', $coupon->endDay);
        self::assertSame(['periods' => 3, 'discount' => 25.0, 'discountType' => 'percent'], $coupon->getDiscount($planId));
        self::assertNull($coupon->getDiscount($this->plan()), 'no discount on another plan');
        self::assertSame([$planId], array_keys($coupon->getDiscounts()));
    }

    public function testUnknownCodeThrows(): void
    {
        $this->expectException(NoSuchCouponCodeFound::class);
        (new CouponTable())->setByName('NOPE');
    }

    public function testInactiveDiscountIsIgnored(): void
    {
        $planId = $this->plan();
        $coupon = $this->coupon($planId, 25);
        $this->db->query('UPDATE couponPrice SET isActive = 0', []);

        self::assertNull($coupon->getDiscount($planId));
        self::assertFalse($coupon->getDiscounts()[$planId]['isActive']);
    }

    public function testUsedCountsEachUse(): void
    {
        $coupon = $this->coupon($this->plan(), 10);
        $coupon->used();
        $coupon->used();

        self::assertSame(2, (int) $coupon->timesUsed);
    }

    /**
     * @return iterable<string, array{array<string, int|null>, string|null}>
     */
    public static function validatorCases(): iterable
    {
        yield 'valid' => [[], null];
        yield 'no limits at all' => [['start' => null, 'end' => null, 'times' => null], null];
        yield 'not started' => [['start' => self::NOW + 1], CouponValidator::COUPON_NOT_YET_ACTIVE];
        yield 'ended' => [['end' => self::NOW - 1], CouponValidator::COUPON_EXPIRED];
        yield 'used up' => [['times' => 2, 'timesUsed' => 2], CouponValidator::COUPON_LIMIT_EXCEEDED];
        yield 'one use left' => [['times' => 2, 'timesUsed' => 1], null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validatorCases')]
    public function testValidator(array $coupon, ?string $error): void
    {
        $this->coupon($this->plan(), 10, coupon: $coupon + [
            'name' => 'CODE',
            'start' => self::NOW - self::DAY,
            'end' => self::NOW + self::DAY,
        ]);
        $validator = new CouponValidator();

        self::assertSame($error === null, $validator->isValid('CODE'));
        self::assertSame($error === null ? [] : [$error], array_keys($validator->getMessages()));
    }

    public function testValidatorRejectsUnknownAndNonStringCodes(): void
    {
        $validator = new CouponValidator();

        self::assertFalse($validator->isValid('MISSING'));
        self::assertSame([CouponValidator::NOT_EXIST], array_keys($validator->getMessages()));
        self::assertFalse($validator->isValid(['CODE']));
    }
}
