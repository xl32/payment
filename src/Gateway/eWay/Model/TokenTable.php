<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\eWay\Model;

use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;

/** Saved eWay card: token is the TokenCustomerID. */
class TokenTable extends AbstractCreditCardTable
{
    public $country;

    public function __construct($id = null)
    {
        $this->goodFields[] = 'country';
        parent::__construct('eWayToken', $id);
    }
}
