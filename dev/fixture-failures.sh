#!/bin/sh
# P5B B2 M-04: the browser fixtures fail visibly. A failure during bootstrap, at the database
# connection or inside the fixture must exit 1 with a diagnostic, never 0 (Laravel's console
# handler reports an uncaught exception and exits 0). Needs a migrated synthetic database;
# changes nothing in it: every case fails before the fixture writes.
set -eu
test "$APP_ENV:$DB_HOST:$DB_DATABASE" = testing:sql:inverno_testing
empty=$(mktemp -d)
trap 'rm -rf "$empty"' EXIT
mkdir -p "$empty/framework/views" "$empty/logs" "$empty/app/private"
expect() {
    want=$1
    shift
    set +e
    out=$("$@" 2>&1)
    got=$?
    set -e
    if [ "$got" != "$want" ]; then
        echo "FAIL: exit $got, expected $want: $*"
        echo "$out" | head -5
        exit 1
    fi
    echo "exit $got as expected: $* :: $(echo "$out" | head -1 | cut -c1-110)"
}
for fixture in film edition; do
    # Bootstrap: a malformed synthetic lookup key fails while the application boots.
    expect 1 env LOOKUP_KEYS=malformed php tests/$fixture.php /nonexistent
    # Connection initialization: nothing listens on port 1.
    expect 1 env DB_PORT=1 php tests/$fixture.php /nonexistent
done
# Inside the fixture: a missing original, and missing prepared sources (empty storage).
expect 1 env LARAVEL_STORAGE_PATH="$empty" php tests/film.php /nonexistent
expect 1 env LARAVEL_STORAGE_PATH="$empty" php tests/edition.php
# The environment guard still refuses outside testing.
expect 2 env APP_ENV=production php tests/film.php /nonexistent
expect 2 env APP_ENV=production php tests/edition.php
echo 'Fixture failures exit non-zero.'
