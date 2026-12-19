<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\PayPal\Model;

use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;

/** Saved PayPal vault card: token is the vault credit card id. */
class PayPalVaultTable extends AbstractCreditCardTable
{
    public function __construct($id = null)
    {
        parent::__construct('PayPalVault', $id);
    }
}
