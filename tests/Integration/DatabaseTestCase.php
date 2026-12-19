<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Coupon\Model\CouponTable;
use CodeIT\Payment\Env;
use CodeIT\PaymentTest\Support\Database;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

/**
 * Each test gets a new in-memory database and a clock frozen at NOW.
 */
abstract class DatabaseTestCase extends TestCase
{
    /** 2026-01-15 12:00:00 UTC */
    protected const NOW = 1768478400;
    protected const DAY = 86400;

    protected Adapter $db;

    protected function setUp(): void
    {
        Env::reset();
        Env::configure(['currency' => 'USD', 'siteName' => 'Test', 'logFile' => null]);
        Env::freezeTime(self::NOW);
        $this->db = Database::create();
    }

    protected function tearDown(): void
    {
        Env::reset();
    }

    protected function insert(string $table, array $row): int
    {
        $columns = implode(', ', array_map(static fn ($c) => "\"$c\"", array_keys($row)));
        $marks = implode(', ', array_fill(0, \count($row), '?'));
        $this->db->query("INSERT INTO \"$table\" ($columns) VALUES ($marks)", array_values($row));

        return (int) $this->db->getDriver()->getLastGeneratedValue();
    }

    protected function row(string $table, int $id): array
    {
        return (array) $this->db->query("SELECT * FROM \"$table\" WHERE id = ?", [$id])->current();
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql, array $params = []): array
    {
        return array_map(static fn ($row) => (array) $row, iterator_to_array($this->db->query($sql, $params), false));
    }

    protected function plan(float $price = 10.0, string $period = 'month'): int
    {
        return $this->insert('subscriptionPlan', ['typeId' => 1, 'price' => $price, 'period' => $period]);
    }

    /**
     * A coupon with one discount on $planId.
     */
    protected function coupon(
        int $planId,
        float $discount,
        string $type = 'percent',
        int $periods = 1,
        array $coupon = []
    ): CouponTable {
        $id = $this->insert('coupon', $coupon + ['name' => 'CODE' . random_int(1000, 9999), 'description' => 'Promo']);
        $this->insert('couponPrice', [
            'couponId' => $id,
            'planId' => $planId,
            'periods' => $periods,
            'discount' => $discount,
            'discountType' => $type,
        ]);

        return new CouponTable($id);
    }

    protected function plusMonth(int $time): int
    {
        return strtotime('+1 month', $time);
    }
}
