<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Integration;

use CodeIT\Payment\Gateway\Exception\NoCreditCardsFound;
use CodeIT\Payment\Gateway\eWay\Model\TokenTable;

final class CreditCardTableTest extends DatabaseTestCase
{
    private function card(int $userId, int $expires, string $token = 'tok'): void
    {
        (new TokenTable())->create([
            'id' => $userId,
            'userId' => $userId,
            'expires' => $expires,
            'cardNumber' => '************1111',
            'cardExpireMonth' => '01',
            'cardExpireYear' => 2030,
            'token' => $token,
            'country' => 'au',
        ]);
    }

    public function testSavingACardReplacesTheUsersPreviousCard(): void
    {
        $this->card(5, self::NOW + self::DAY, 'old');
        $this->card(5, self::NOW + self::DAY, 'new');

        $card = (new TokenTable())->get(5);
        self::assertSame('new', $card->token);
        self::assertSame('au', $card->country);
        self::assertCount(1, $this->rows('SELECT id FROM eWayToken'));
    }

    public function testExpiredCardsAreDeletedWhenSearched(): void
    {
        $this->card(5, self::NOW - 1);
        $this->card(6, self::NOW + self::DAY);

        $found = (new TokenTable())->find([]);

        self::assertSame([6], array_map(static fn ($row) => (int) $row->id, iterator_to_array($found, false)));
        self::assertCount(1, $this->rows('SELECT id FROM eWayToken'));
    }

    public function testMissingCardThrows(): void
    {
        $this->expectException(NoCreditCardsFound::class);
        (new TokenTable())->get(404);
    }
}
