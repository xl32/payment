<?php

declare(strict_types=1);

namespace CodeIT\Payment\Model;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Env;

/**
 * Money movements reported by a gateway. Refunds are stored with a negative amount,
 * so SUM(amount) per invoice is what the payer has actually paid.
 */
class TransactionTable extends AppTable
{
    public const TYPE_COMPLETED = 'Completed';
    public const TYPE_REFUNDED = 'Refunded';

    public $invoiceId;
    public $paymentMethod;
    public $txnNumber;
    public $authCode;
    public $type;
    public $paymentFee;
    public $amount;
    public $created;
    public $currency;

    protected $goodFields = [
        'id',
        'invoiceId',
        'paymentMethod',
        'txnNumber',
        'authCode',
        'type',
        'paymentFee',
        'amount',
        'created',
        'currency',
    ];

    public function __construct($id = null)
    {
        parent::__construct('transaction', $id);
    }

    /** Records a transaction; 'created' defaults to now and 'currency' to Env::currency(). */
    public function create($params)
    {
        $params['created'] ??= Env::now();
        $params['currency'] ??= Env::currency();

        return parent::create($params);
    }

    /** txnNumber of the completed payment of an invoice, null when there is none. */
    public function findCompletedTxnNumber(int $invoiceId): ?string
    {
        $row = $this->findSimple([
            ['invoiceId', '=', $invoiceId],
            ['type', '=', self::TYPE_COMPLETED],
        ], 1, 0, 'id desc', $total, ['txnNumber'])->current();

        return $row ? (string) $row->txnNumber : null;
    }
}
