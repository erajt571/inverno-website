<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use DomainException;

final class PricingException extends DomainException
{
    private function __construct(
        public readonly string $codeKey,
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public static function invalid(string $codeKey, string $message): self
    {
        return new self($codeKey, 422, $message);
    }

    public static function conflict(string $codeKey, string $message): self
    {
        return new self($codeKey, 409, $message);
    }

    public static function workload(string $codeKey, string $message): self
    {
        return new self($codeKey, 422, $message);
    }

    public static function overflow(string $message = 'Amount exceeds supported integer bounds.'): self
    {
        return new self('overflow', 409, $message);
    }

    public static function invariant(string $message = 'Pricing invariant violated.'): self
    {
        return new self('invariant', 409, $message);
    }
}
