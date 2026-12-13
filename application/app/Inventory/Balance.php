<?php

declare(strict_types=1);

namespace App\Inventory;

use InvalidArgumentException;

final readonly class Balance
{
    public const MAX = 4294967295; // MariaDB INT UNSIGNED

    public int $available;

    public int $shortage;

    public function __construct(
        public int $revision,
        public int $physical,
        public int $reserved,
    ) {
        if ($revision < 1 || $revision > self::MAX || min($physical, $reserved) < 0 || max($physical, $reserved) > self::MAX) {
            throw new InvalidArgumentException('Invalid stock balance.');
        }
        $this->available = max(0, $physical - $reserved);
        $this->shortage = max(0, $reserved - $physical);
    }
}
