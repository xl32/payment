<?php

declare(strict_types=1);

namespace CodeIT\Payment\Form\Validator;

use CodeIT\Model\AppTable;
use CodeIT\Payment\Coupon\Model\CouponTable;
use CodeIT\Payment\Env;
use Laminas\Validator\AbstractValidator;

/**
 * Accepts a coupon code that exists, has started, has not ended and is under its
 * usage limit.
 *
 *     $inputFilter->add(['name' => 'coupon', 'validators' => [new Coupon()]]);
 */
class Coupon extends AbstractValidator
{
    public const NOT_EXIST = 'aexist';
    public const COUPON_NOT_YET_ACTIVE = 'anotyetactive';
    public const COUPON_EXPIRED = 'aexpired';
    public const COUPON_LIMIT_EXCEEDED = 'aexceeded';

    protected $messageTemplates = [
        self::NOT_EXIST => 'Coupon code entered is invalid',
        self::COUPON_NOT_YET_ACTIVE => 'Coupon code entered is not yet active',
        self::COUPON_EXPIRED => 'Coupon code entered is expired',
        self::COUPON_LIMIT_EXCEEDED => 'Coupon code usage limit exceeded',
    ];

    private AppTable $model;

    /**
     * @param AppTable|null $model coupon table, CouponTable by default
     * @param string $field column holding the code
     */
    public function __construct(?AppTable $model = null, private string $field = 'name')
    {
        foreach ($this->messageTemplates as $key => $message) {
            $this->messageTemplates[$key] = _($message);
        }
        parent::__construct();
        $this->model = $model ?? new CouponTable();
    }

    public function isValid($value): bool
    {
        $this->setValue($value);
        $coupon = \is_scalar($value) ? $this->model->select([$this->field => (string) $value])->current() : null;
        if (!$coupon) {
            $this->error(self::NOT_EXIST);

            return false;
        }

        $now = Env::now();
        if ($coupon->start && (int) $coupon->start > $now) {
            $this->error(self::COUPON_NOT_YET_ACTIVE);

            return false;
        }

        if ($coupon->end && (int) $coupon->end < $now) {
            $this->error(self::COUPON_EXPIRED);

            return false;
        }

        if ($coupon->times && (int) $coupon->timesUsed >= (int) $coupon->times) {
            $this->error(self::COUPON_LIMIT_EXCEEDED);

            return false;
        }

        return true;
    }
}
