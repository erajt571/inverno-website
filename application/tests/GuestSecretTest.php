<?php

namespace Tests;

use App\Identity\GuestSecret;
use DomainException;
use PHPUnit\Framework\TestCase;

final class GuestSecretTest extends TestCase
{
    public function test_separate_verifier_and_sealed_copy_are_bound_to_scope_and_epoch(): void
    {
        $secrets = new GuestSecret(random_bytes(32));
        $first = $secrets->issue('fictional-a:1');
        $token = $secrets->recover('fictional-a:1', $first['sealed'], $first['verifier']);
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{43}$/', $token);
        self::assertStringNotContainsString($token, $first['sealed']);
        self::assertTrue($secrets->matches('fictional-a:1', $token, $first['verifier']));
        self::assertFalse($secrets->matches('fictional-b:1', $token, $first['verifier']));
        self::assertFalse($secrets->matches('fictional-a:2', $token, $first['verifier']));
        $second = $secrets->issue('fictional-a:1');
        self::assertFalse($secrets->matches('fictional-a:1', $token, $second['verifier']));
        $this->expectException(DomainException::class);
        $secrets->recover('fictional-a:1', $first['sealed'], $second['verifier']);
    }
}
