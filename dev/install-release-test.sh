#!/bin/sh
# P6: a failed host probe blocks install-release.sh --switch and leaves current unchanged.
#   sh dev/install-release-test.sh [path/to/install-release.sh]
# Synthetic only: a throwaway base and artifact in a temporary folder, and a stub `php` on PATH
# that stands in for `php artisan ops:probe` with a chosen exit status. Nothing else is touched.
set -eu
script=$(cd "$(dirname "${1:-/checks/install-release.sh}")" && pwd)/$(basename "${1:-/checks/install-release.sh}")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
old=1111111111111111111111111111111111111111
new=2222222222222222222222222222222222222222
base="$work/base"
mkdir -p "$base/releases/$old" "$base/shared/storage" "$work/bin" "$work/artifact"
ln -s "releases/$old" "$base/current"
printf 'APP_RELEASE=%s\n' "$new" > "$base/shared/.env"
# The artifact, built like dev/release.sh: RELEASE.json, SHA256SUMS, outer checksum.
(cd "$work/artifact" && mkdir storage && printf 'synthetic\n' > artisan \
    && printf '{"commit":"%s","tree":"0"}\n' "$new" > RELEASE.json \
    && find . -type f ! -name SHA256SUMS | LC_ALL=C sort | xargs sha256sum > SHA256SUMS \
    && tar -czf "$work/inverno.tar.gz" .)
(cd "$work" && sha256sum inverno.tar.gz > inverno.tar.gz.sha256)
# The stub probe: exit status from PROBE_EXIT.
printf '#!/bin/sh\necho "stub probe exit $PROBE_EXIT"\nexit "$PROBE_EXIT"\n' > "$work/bin/php"
chmod +x "$work/bin/php"
run() { # expected-exit probe-exit [--switch]
    want=$1 probe=$2
    shift 2
    set +e
    out=$(PATH="$work/bin:$PATH" PROBE_EXIT=$probe INVERNO_APPROVED_COMMIT=$new sh "$script" "$base" "$work/inverno.tar.gz" "$@" 2>&1)
    got=$?
    set -e
    test "$got" = "$want" || { echo "FAIL: exit $got, expected $want (probe $probe $*)"; echo "$out" | tail -5; exit 1; }
}
current() { readlink "$base/current"; }

# A probe with gaps (1) or one that cannot run (127) refuses --switch; current is unchanged.
for probe in 1 127; do
    run 2 "$probe" --switch
    test "$(current)" = "releases/$old" || { echo "FAIL: current moved to $(current) after probe exit $probe"; exit 1; }
    test ! -e "$base/current.next" || { echo 'FAIL: current.next left behind'; exit 1; }
    echo "probe exit $probe: --switch refused, current -> $(current)"
done
# Without --switch a failed probe only reports; nothing live changes.
run 0 1
test "$(current)" = "releases/$old"
echo 'probe exit 1 without --switch: staged only, current unchanged'
# Control: the same release with a passing probe switches.
run 0 0 --switch
test "$(current)" = "releases/$new" || { echo "FAIL: control did not switch ($(current))"; exit 1; }
echo "probe exit 0: --switch applied, current -> $(current)"
echo 'install-release.sh: a failed probe never switches.'
