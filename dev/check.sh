#!/bin/sh
set -eu
test "$(php -r 'echo PHP_VERSION;')" = 8.4.28
test "$(node -v)" = v24.24.0
test "$(npm -v)" = 11.21.3
composer --version
composer validate --strict
composer install --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer audit --locked
npm ci --ignore-scripts
npm audit --audit-level=moderate
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress --memory-limit=512M
# A real assertion failure must return PHPUnit's failure status, not a runner error.
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
cat > "$fixture/FailureTest.php" <<'PHP'
<?php
final class FailureTest extends PHPUnit\Framework\TestCase {
    public function test_gate(): void { self::assertSame(1, 2); }
}
PHP
result=0
vendor/bin/phpunit --no-configuration "$fixture/FailureTest.php" > "$fixture/output" || result=$?
test "$result" -eq 1
grep -q 'Failures: 1' "$fixture/output"
echo 'Intentional failing assertion correctly rejected (1).'
# P6: install-release.sh switches only to a freshly verified release (trusted digest, identity, contents,
# destinations, links, probe) and leaves current unchanged on every refusal.
sh /checks/install-release-test.sh
sh /checks/test.sh
