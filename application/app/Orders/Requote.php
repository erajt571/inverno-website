<?php

declare(strict_types=1);

namespace App\Orders;

use DomainException;

final class Requote extends DomainException
{
    public function __construct(public readonly Quote $current)
    {
        parent::__construct('Review and agree to the current quotation.');
    }
}
