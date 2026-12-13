<?php

declare(strict_types=1);

namespace App\Integrity;

use InvalidArgumentException;
use OverflowException;

final readonly class Poisha
{
    public function __construct(public int $value) {}

    public function plus(self $other): self
    {
        return self::checked($this->value + $other->value);
    }

    public function minus(self $other): self
    {
        return self::checked($this->value - $other->value);
    }

    public function times(int $quantity): self
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }

        return self::checked($this->value * $quantity);
    }

    private static function checked(int|float $result): self
    {
        if (! is_int($result)) {
            throw new OverflowException('Amount exceeds signed BIGINT.');
        }

        return new self($result);
    }
}
