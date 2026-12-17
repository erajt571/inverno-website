#!/bin/sh
# P6 host-side release staging (docs/p6-deployment.md). Run on the qualified host by the technical
# custodian, only after the owner's explicit approval to deploy that exact commit:
#   INVERNO_APPROVED_COMMIT=<commit> sh install-release.sh <base> <artifact.tar.gz> [--switch]
# <base> holds releases/, shared/.env and shared/storage. Without --switch the release is only
# verified and staged next to the live one, and the read-only host probe runs from it; nothing live
# changes. --switch repoints <base>/current at it, which is the deployment itself: run it only inside
# the approved window, after the verified backup, maintenance mode and migrations (deployment doc).
set -eu
base=${1:?usage: install-release.sh <base> <artifact.tar.gz> [--switch]}
artifact=${2:?usage: install-release.sh <base> <artifact.tar.gz> [--switch]}
approved=${INVERNO_APPROVED_COMMIT:?set INVERNO_APPROVED_COMMIT to the exact approved commit}
refuse() { echo "Refused: $1" >&2; exit 2; }
echo "$approved" | grep -Eq '^[0-9a-f]{40}$' || refuse 'INVERNO_APPROVED_COMMIT must be a full commit id'
test -f "$base/shared/.env" && test -d "$base/shared/storage" || refuse "$base/shared/.env or $base/shared/storage is missing"
(cd "$(dirname "$artifact")" && sha256sum -c "$(basename "$artifact").sha256") || refuse 'artifact checksum'
stage="$base/releases/.staging-$$"
mkdir -p "$base/releases"
mkdir "$stage"
trap 'rm -rf "$stage"' EXIT
tar -xzf "$artifact" -C "$stage"
commit=$(sed -n 's/^{"commit":"\([0-9a-f]\{40\}\)".*/\1/p' "$stage/RELEASE.json")
test "$commit" = "$approved" || refuse "the artifact is $commit, not the approved commit"
(cd "$stage" && sha256sum -c --quiet SHA256SUMS) || refuse 'a file in the artifact does not match SHA256SUMS'
dest="$base/releases/$commit"
if [ ! -e "$dest" ]; then
    rm -rf "$stage/storage"
    ln -s "$base/shared/storage" "$stage/storage"
    ln -s "$base/shared/.env" "$stage/.env"
    mv "$stage" "$dest"
fi
echo "Staged $dest"
# A probe that reports a gap or cannot run (exit not 0) blocks --switch: current stays as it was.
probe=0
(cd "$dest" && php artisan ops:probe) || probe=$?
test "$probe" -eq 0 || echo 'The probe reported gaps: resolve each before switching.'
if [ "${3:-}" = --switch ]; then
    test "$probe" -eq 0 || refuse "the host probe failed (exit $probe); current is unchanged"
    grep -qx "APP_RELEASE=$commit" "$base/shared/.env" || refuse 'shared/.env must set APP_RELEASE to this commit first'
    ln -sfn "releases/$commit" "$base/current.next"
    mv -T "$base/current.next" "$base/current"
    echo "current -> releases/$commit"
fi
