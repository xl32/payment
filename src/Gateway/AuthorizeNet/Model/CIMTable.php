<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\AuthorizeNet\Model;

use CodeIT\Payment\Gateway\Model\AbstractCreditCardTable;

/** Saved Authorize.Net CIM card: token is the customer payment profile id. */
class CIMTable extends AbstractCreditCardTable
{
    public $customerProfileId;

    public function __construct($id = null)
    {
        $this->goodFields[] = 'customerProfileId';
        parent::__construct('authorizeNetCIM', $id);
    }
}
