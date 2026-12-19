<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Model;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Env;
use CodeIT\Payment\Gateway\Exception\NoCreditCardsFound;

/**
 * A saved card: the gateway token plus what may be shown to the user (masked
 * number, type, expiry, billing address). One card per user: the row id is the
 * user id, and saving a new card replaces the old one.
 *
 * Expired cards are deleted when found by findSimple()/find().
 */
abstract class AbstractCreditCardTable extends AppTable
{
    public $userId;
    public $expires;
    public $cardType;
    public $cardNumber;
    public $cardExpireMonth;
    public $cardExpireYear;
    public $token;
    public $name;
    public $address;
    public $address2;
    public $city;
    public $state;
    public $zip;

    protected $goodFields = [
        'id',
        'userId',
        'expires',
        'cardType',
        'cardNumber',
        'cardExpireMonth',
        'cardExpireYear',
        'token',
        'name',
        'address',
        'address2',
        'city',
        'state',
        'zip',
    ];

    public function findSimple($params, $limit = 0, $offset = 0, $orderBy = false, &$total = null, $columns = ['id'])
    {
        $expired = parent::findSimple(
            array_merge($params, [['expires', '<', Env::now()]]),
            0,
            0,
            false,
            $ignored,
            ['id']
        );
        foreach ($expired as $row) {
            $this->deleteById($row->id);
        }

        return parent::findSimple($params, $limit, $offset, $orderBy, $total, $columns);
    }

    /** Saves a card, replacing the one with the same id. */
    public function create($params)
    {
        $lock = 'card' . $params['userId'];
        $this->getLock($lock);
        try {
            if (!empty($params['id'])) {
                $this->deleteById($params['id']);
            }

            return parent::create($params);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * @throws NoCreditCardsFound
     */
    public function get($id, $publicOnly = false)
    {
        try {
            return parent::get($id, $publicOnly);
        } catch (\Exception $e) {
            throw new NoCreditCardsFound(null, $e);
        }
    }
}
