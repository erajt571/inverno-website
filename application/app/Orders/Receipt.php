<?php

declare(strict_types=1);

namespace App\Orders;

use SensitiveParameter;

final readonly class Receipt
{
    public function __construct(
        public string $reference,
        public int $totalMin,
        public int $totalMax,
        public bool $deliveryAgreed,
        #[SensitiveParameter] private string $token,
        public string $status = 'pending',
        public ?string $bagRevision = null,
    ) {}

    public function privateToken(): string
    {
        return $this->token;
    }

    /** @return array<string,string> */
    public function __debugInfo(): array
    {
        return ['reference' => $this->reference];
    }
}
