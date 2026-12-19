<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\Exception;

/** Marker for every payment gateway error: catch this to handle them all. */
interface ExceptionInterface extends \Throwable
{
}
