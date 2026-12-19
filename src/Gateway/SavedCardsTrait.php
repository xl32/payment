<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway;

use CodeIT\Payment\Gateway\Exception\NoCreditCardsFound;
use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;
use CodeIT\Payment\Invoice\Model\InvoiceTable;

/**
 * Card lookup for gateways that charge a saved card (one card per user, the row id
 * is the user id).
 */
trait SavedCardsTrait
{
    protected ?AbstractCreditCardTable $cardTable = null;

    abstract protected function createCardTable(): AbstractCreditCardTable;

    public function setCardTable(AbstractCreditCardTable $cardTable): static
    {
        $this->cardTable = $cardTable;

        return $this;
    }

    public function getCardTable(): AbstractCreditCardTable
    {
        return $this->cardTable ??= $this->createCardTable();
    }

    /**
     * The saved card of a user.
     *
     * @throws NoCreditCardsFound
     */
    public function getCard(int|string $userId): \ArrayObject
    {
        return $this->getCardTable()->get($userId);
    }

    public function hasCard(int|string $userId): bool
    {
        return $this->getCardTable()->findSimple([['id', '=', $userId]])->count() > 0;
    }

    /**
     * @throws NoCreditCardsFound
     */
    protected function cardForInvoice(InvoiceTable $invoice): \ArrayObject
    {
        if (!$invoice->userId || !$this->hasCard($invoice->userId)) {
            throw new NoCreditCardsFound();
        }

        return $this->getCard($invoice->userId);
    }
}
