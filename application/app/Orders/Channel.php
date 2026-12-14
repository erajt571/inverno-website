<?php

declare(strict_types=1);

namespace App\Orders;

use App\Identity\OwnerAccess;
use App\Models\User;
use SensitiveParameter;

// Construct only from a server-managed browser secret or the authenticated Studio session.
final readonly class Channel
{
    private function __construct(public string $source, private string $actor, private ?int $epoch) {}

    public static function website(#[SensitiveParameter] string $proof): self
    {
        abort_unless(strlen($proof) === 32, 403);

        return new self('website', 'browser:'.hash('sha256', $proof), null);
    }

    public static function instagram(User $owner, int $sessionEpoch): self
    {
        abort_unless($owner->exists && $owner->getKey() === 1 && $sessionEpoch > 0, 403);

        return new self('instagram', 'owner:1', $sessionEpoch);
    }

    public function actor(): string
    {
        return $this->actor;
    }

    public function authorize(): void
    {
        if ($this->epoch !== null) {
            (new OwnerAccess)->lockOwner($this->epoch);
        }
    }

    public function ownerEpoch(): int
    {
        abort_unless($this->epoch !== null, 403);

        return $this->epoch;
    }
}
