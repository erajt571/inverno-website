#!/bin/sh
# P5B B2 note 3: the restore-safety groups on their own, each from a freshly migrated synthetic
# database and isolated empty storage, so they cannot lean on history or media an earlier group
# left behind. Runs after every other check: it replaces the populated test database.
# P6 m-05: two processes (p5-restore-safety, p6-restore-safety) under the same pinned 128M limit.
set -eu
test "$APP_ENV:$DB_HOST:$DB_DATABASE:$DB_USERNAME" = testing:sql:inverno_testing:fixture
test ! -f .env
test ! -f bootstrap/cache/config.php
export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
export LOOKUP_KEYS="$(php -r 'echo require "tests/lookupKeys.php";')"
storage=$(mktemp -d)
trap 'rm -rf "$storage"' EXIT
export LARAVEL_STORAGE_PATH="$storage"
for group in p5-restore-safety p6-restore-safety; do
  rm -rf "$storage"/*
  mkdir -p "$storage/framework/views" "$storage/logs" "$storage/app/private"
  php artisan migrate:fresh --no-interaction
  # Nothing to lean on: no film, photo, order or owner before the group starts.
  test "$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
      $db = Illuminate\Support\Facades\DB::connection();
      echo $db->table("studio_films")->count() + $db->table("media")->count() + $db->table("orders")->count() + $db->table("users")->count();')" = 0
  test -z "$(find "$storage/app/private" -type f ! -name .writer)"
  vendor/bin/phpunit --fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite --testdox --group "$group" tests
  echo "$group passed on its own from a fresh database and isolated storage."
done
