<?php

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Database\Connectors\MariaDbConnector;
use PDOException;

// HO-06: one wait for an unreachable database, not four. Laravel retries a failed connect once and
// then reconnects and retries the query once, so each query against a host that is down costs four
// connect timeouts. After a connect fails as unreachable (timed out, refused, name not resolved),
// further connects from this process to the same server fail at once with the same error for a
// short window. A PHP-FPM or LSAPI request starts with no such record, so each request waits for
// at most one timeout and then answers 500 or 503. Nothing is logged or changed here.
final class FailFastConnector extends MariaDbConnector
{
    public const WINDOW = 10;

    /** @var array<string,array{int,PDOException}> */
    private static array $unreachable = [];

    /** @param array<int,mixed> $options */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        [$since, $failure] = self::$unreachable[$dsn] ?? [null, null];
        if ($since !== null && hrtime(true) - $since < self::WINDOW * 1_000_000_000) {
            throw $failure;
        }
        try {
            $pdo = parent::createPdoConnection($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            if ($this->causedByLostConnection($e)) {
                self::$unreachable[$dsn] = [hrtime(true), $e];
            }
            throw $e;
        }
        unset(self::$unreachable[$dsn]);

        return $pdo;
    }
}
