#!/bin/sh
# P6: install-release.sh installs only a freshly verified release, refuses existing or aliased
# destinations, needs the separately recorded trusted digest and leaves current unchanged on every
# refusal or failed probe.
#   sh dev/install-release-test.sh [path/to/install-release.sh]
# Synthetic only: throwaway bases and artifacts in a temporary folder, a stub `php` on PATH that
# stands in for `php artisan ops:probe` with a chosen exit status, and a stub `date` that fixes the
# release folder's time. Nothing else is touched.
set -eu
script=$(cd "$(dirname "${1:-/checks/install-release.sh}")" && pwd)/$(basename "${1:-/checks/install-release.sh}")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
work=$(cd "$work" && pwd -P)
old=1111111111111111111111111111111111111111
new=2222222222222222222222222222222222222222
other=3333333333333333333333333333333333333333
tree=4444444444444444444444444444444444444444
mkdir -p "$work/bin" "$work/src"
printf '#!/bin/sh\necho "stub probe exit $PROBE_EXIT"\nexit "$PROBE_EXIT"\n' > "$work/bin/php"
printf '#!/bin/sh\necho "$STAMP"\n' > "$work/bin/date"
chmod +x "$work/bin/php" "$work/bin/date"
fail() { echo "FAIL: $*"; exit 1; }

# An artifact built like dev/release.sh: RELEASE.json, SHA256SUMS, outer .sha256. $4 runs before
# the sums are taken, $5 after (to add a file the sums do not cover).
build() { # name commit tree before after
    d="$work/src/$1"
    mkdir -p "$d/storage/logs"
    (cd "$d" && printf 'synthetic\n' > artisan && : > storage/logs/.gitignore \
        && printf '{"commit":"%s","tree":"%s","php":"8.4.28"}\n' "$2" "$3" > RELEASE.json \
        && eval "$4" && find . -type f ! -name SHA256SUMS | LC_ALL=C sort | xargs sha256sum > SHA256SUMS \
        && eval "$5" && tar -czf "$work/$1.tar.gz" .)
    (cd "$work" && sha256sum "$1.tar.gz" > "$1.tar.gz.sha256")
}
digest() { cut -c1-64 "$work/$1.tar.gz.sha256"; }
newbase() { # path: a base with a live release, shared .env (APP_RELEASE=new) and storage
    mkdir -p "$1/releases/$old" "$1/shared/storage"
    ln -s "releases/$old" "$1/current"
    printf 'APP_RELEASE=%s\n' "$new" > "$1/shared/.env"
}
build good "$new" "$tree" : :
good=$(digest good)
base="$work/base"
newbase "$base"
n=0
# run expected-exit artifact [--switch]; environment: B base, D digest, T tree, P probe exit.
run() {
    want=$1 art=$2
    shift 2
    n=$((n + 1))
    STAMP=20261218T00000${n}Z
    b=${B:-$base}
    before=$(ls -A "$b/releases" 2>/dev/null || true)
    set +e
    out=$(PATH="$work/bin:$PATH" STAMP=$STAMP PROBE_EXIT=${P:-0} INVERNO_APPROVED_COMMIT=$new \
        INVERNO_APPROVED_TREE=${T-$tree} INVERNO_TRUSTED_SHA256=${D-$good} sh "$script" "$b" "$art" "$@" 2>&1)
    got=$?
    set -e
    test "$got" = "$want" || { echo "$out" | tail -5; fail "case $n: exit $got, expected $want"; }
    if [ "$want" != 0 ] || [ "${1:-}" != --switch ]; then
        test "$(readlink "$b/current")" = "releases/$old" || fail "case $n: current moved to $(readlink "$b/current")"
    fi
    test -z "$(find "$b/releases" -maxdepth 1 -name '.staging-*')" || fail "case $n: staging left behind"
    if [ "$want" != 0 ] && [ "${P:-0}" = 0 ]; then
        test "$(ls -A "$b/releases" 2>/dev/null || true)" = "$before" || fail "case $n: a release folder was created"
    fi
    echo "case $n: exit $got. ${out##*Refused: }" | head -1
    unset B D T P # prefix assignments to a function may persist in some shells
}
dest() { echo "$base/releases/$new-20261218T00000$((n + 1))Z"; }

echo '-- trusted digest'
D= run 2 "$work/good.tar.gz"
D=abc run 2 "$work/good.tar.gz"
build decoy "$new" "$tree" 'printf decoy > decoy' :
D=$(digest decoy) run 2 "$work/good.tar.gz"
echo '-- tampered artifact, sidecar or both'
mkdir "$work/t1" "$work/t2" "$work/t3" "$work/t4"
cp "$work/good.tar.gz" "$work/good.tar.gz.sha256" "$work/t1/"
printf x >> "$work/t1/good.tar.gz"
run 2 "$work/t1/good.tar.gz"
cp "$work/decoy.tar.gz" "$work/t2/good.tar.gz"
(cd "$work/t2" && sha256sum good.tar.gz > good.tar.gz.sha256)
run 2 "$work/t2/good.tar.gz"
cp "$work/good.tar.gz" "$work/t3/"
(cd "$work/t3" && sha256sum ../decoy.tar.gz | sed 's#\.\./decoy#good#' > good.tar.gz.sha256)
run 2 "$work/t3/good.tar.gz"
cp "$work/good.tar.gz" "$work/t4/"
run 2 "$work/t4/good.tar.gz"
echo '-- release identity and contents (trusted digest of each crafted archive)'
T=$other run 2 "$work/good.tar.gz"
build commit "$other" "$tree" : :
D=$(digest commit) run 2 "$work/commit.tar.gz"
build tree "$new" "$other" : :
D=$(digest tree) run 2 "$work/tree.tar.gz"
build extra "$new" "$tree" : 'printf x > unlisted'
D=$(digest extra) run 2 "$work/extra.tar.gz"
build altered "$new" "$tree" : 'printf changed > artisan'
D=$(digest altered) run 2 "$work/altered.tar.gz"
build env "$new" "$tree" 'printf APP_KEY=x > .env' :
D=$(digest env) run 2 "$work/env.tar.gz"
build link "$new" "$tree" 'ln -s /etc/passwd leak' :
D=$(digest link) run 2 "$work/link.tar.gz"
(cd "$work/src/good" && printf x > "$work/escape" && tar -czPf "$work/abs.tar.gz" . "$work/escape")
(cd "$work" && sha256sum abs.tar.gz > abs.tar.gz.sha256)
D=$(digest abs) run 2 "$work/abs.tar.gz"
echo '-- existing or aliased destinations'
mkdir "$(dest)"
run 2 "$work/good.tar.gz"
ln -s "$work/nowhere" "$(dest)"
run 2 "$work/good.tar.gz"
ln -s "$old" "$(dest)"
run 2 "$work/good.tar.gz"
ln -s nowhere "$base/current.next"
run 2 "$work/good.tar.gz" --switch
test "$(readlink "$base/current.next")" = nowhere || fail 'current.next was changed'
rm "$base/current.next"
newbase "$work/b1" && mv "$work/b1/releases" "$work/b1/r" && ln -s r "$work/b1/releases"
B=$work/b1 run 2 "$work/good.tar.gz"
newbase "$work/b2" && mv "$work/b2/shared/storage" "$work/b2/s" && ln -s ../s "$work/b2/shared/storage"
B=$work/b2 run 2 "$work/good.tar.gz"
newbase "$work/b3" && mv "$work/b3/shared/.env" "$work/b3/e" && ln -s ../e "$work/b3/shared/.env"
B=$work/b3 run 2 "$work/good.tar.gz"
echo '-- host probe'
for probe in 1 127; do P=$probe run 2 "$work/good.tar.gz" --switch; done
P=1 run 0 "$work/good.tar.gz"
echo '-- the named PHP runs the probe, not the first on PATH'
printf '#!/bin/sh\necho "named PHP"\nexit 1\n' > "$work/named"
chmod +x "$work/named"
export INVERNO_PHP="$work/named"
P=1 run 2 "$work/good.tar.gz" --switch
echo "$out" | grep -qx 'named PHP' || fail 'INVERNO_PHP was not used'
unset INVERNO_PHP
echo '-- control: a verified release with a passing probe switches'
run 0 "$work/good.tar.gz" --switch
live="releases/$new-20261218T00000${n}Z"
test "$(readlink "$base/current")" = "$live" || fail "control did not switch ($(readlink "$base/current"))"
test "$(readlink "$base/$live/.env")" = "$base/shared/.env" && test "$(readlink "$base/$live/storage")" = "$base/shared/storage" \
    || fail 'control links are not the shared ones'
test ! -e "$base/current.next" || fail 'current.next left behind'
echo "install-release.sh: $n cases; only a freshly verified release with a passing probe switches."
