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
# Exercise the offline downgrade before any durable order fixtures exist.
set -- --fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite --testdox
vendor/bin/phpunit "$@" --group empty-order-history tests
vendor/bin/phpunit "$@" --group studio-upgrade tests
vendor/bin/phpunit "$@" --group finance-upgrade tests
# Leaves lookup generation 4 active, so the main group also exercises the projections.
vendor/bin/phpunit "$@" --group p5-identity tests
vendor/bin/phpunit "$@" --exclude-group empty-order-history --exclude-group studio-upgrade --exclude-group finance-upgrade --exclude-group p5-operations --exclude-group p5-identity --exclude-group p5-recovery tests
# P5A suites run in their own processes: the main group already sits near the pinned 128M limit.
vendor/bin/phpunit "$@" --group p5-operations tests
# Last: back up the whole populated history and restore it into the separate database.
vendor/bin/phpunit "$@" --group p5-recovery --exclude-group p5-restore-safety tests
# Then the restore-safety corrections, in their own process under the same 128M limit.
vendor/bin/phpunit "$@" --group p5-restore-safety tests
cat storage/logs/p5a-drill.json
