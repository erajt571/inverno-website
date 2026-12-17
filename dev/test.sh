#!/bin/sh
set -eu
test "$APP_ENV:$DB_HOST:$DB_DATABASE:$DB_USERNAME" = testing:sql:inverno_testing:fixture
test ! -f .env
test ! -f bootstrap/cache/config.php
export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
# Four synthetic lookup key versions for the P5A generation, rotation and lock-cycle tests.
export LOOKUP_KEYS="$(php -r 'echo require "tests/lookupKeys.php";')"
mkdir -p storage/framework/views storage/logs bootstrap/cache
npm run typecheck
npm run build
php artisan migrate --no-interaction
php artisan migrate:rollback --no-interaction
php artisan migrate --no-interaction
# B2 M-04: the browser fixtures exit non-zero on bootstrap, connection and fixture failures.
sh /checks/fixture-failures.sh
# Exercise the offline downgrade before any durable order fixtures exist.
set -- --fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite --testdox
vendor/bin/phpunit "$@" --group empty-order-history tests
vendor/bin/phpunit "$@" --group studio-upgrade tests
vendor/bin/phpunit "$@" --group finance-upgrade tests
# Leaves lookup generation 4 active, so the main group also exercises the projections.
vendor/bin/phpunit "$@" --group p5-identity tests
vendor/bin/phpunit "$@" --exclude-group empty-order-history --exclude-group studio-upgrade --exclude-group finance-upgrade --exclude-group p5-operations --exclude-group p5-identity --exclude-group p5-recovery --exclude-group p5b-b2 --exclude-group p6 tests
# P5B B2 additions to the shared suites, in their own process for the same reason as P5A below.
vendor/bin/phpunit "$@" --group p5b-b2 tests
# P6 carry-forward: database outage timing (HO-06) and the read-only host probe (HO-02, RS-04).
vendor/bin/phpunit "$@" --group p6 tests
# P5A suites run in their own processes: the main group already sits near the pinned 128M limit.
vendor/bin/phpunit "$@" --group p5-operations tests
# Last: back up the whole populated history and restore it into the separate database.
vendor/bin/phpunit "$@" --group p5-recovery --exclude-group p5-restore-safety --exclude-group p6-restore-safety tests
# Then the restore-safety corrections, in their own process under the same 128M limit.
vendor/bin/phpunit "$@" --group p5-restore-safety tests
# P6 m-05: the rest of the restore-safety tests in a second process, under the same limit.
vendor/bin/phpunit "$@" --group p6-restore-safety tests
cat storage/logs/p5a-drill.json
