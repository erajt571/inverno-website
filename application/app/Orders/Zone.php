<?php

declare(strict_types=1);

namespace App\Orders;

// A trusted classification, never a price or a boundary guessed from the address.
enum Zone: string
{
    case Inside = 'inside';
    case Outside = 'outside';
    case Unknown = 'unknown';
}
