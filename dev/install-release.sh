#!/bin/sh
# P6 host-side release staging (docs/deployment.md). Run on the qualified host by the technical
# custodian, only after the owner's explicit approval to deploy that exact commit:
#   INVERNO_APPROVED_COMMIT=<commit> INVERNO_APPROVED_TREE=<tree> INVERNO_TRUSTED_SHA256=<digest> \
#     sh install-release.sh <base> <artifact.tar.gz> [--switch]
# The trusted digest is the archive SHA-256 recorded with the approval, typed from that record: never
# copied from the .sha256 file that travels with the archive. <base> holds releases/, shared/.env and
# shared/storage. Every run verifies the archive before unpacking it and installs a fresh release
# folder, releases/<commit>-<UTC time>; an existing path there is refused, never reused. Without
# --switch the release is only staged next to the live one and the read-only host probe runs from
# it; nothing live changes. --switch repoints <base>/current at the release this run just verified,
# which is the deployment itself: run it only inside the approved window, after the verified backup,
# maintenance mode and migrations (deployment doc). Any refusal leaves current unchanged. INVERNO_PHP names the PHP 8.4 command line
# program where plain `php` is another version, as on most cPanel servers.
set -eu
usage='usage: install-release.sh <base> <artifact.tar.gz> [--switch]'
artifact=${2:?$usage}
approved=${INVERNO_APPROVED_COMMIT:?set INVERNO_APPROVED_COMMIT to the exact approved commit}
tree=${INVERNO_APPROVED_TREE:?set INVERNO_APPROVED_TREE to the approved commit tree}
trusted=${INVERNO_TRUSTED_SHA256:?set INVERNO_TRUSTED_SHA256 to the archive digest recorded with the approval}
php=${INVERNO_PHP:-php}
refuse() { echo "Refused: $1" >&2; exit 2; }
echo "$approved" | grep -Eqx '[0-9a-f]{40}' || refuse 'INVERNO_APPROVED_COMMIT must be a full commit id'
echo "$tree" | grep -Eqx '[0-9a-f]{40}' || refuse 'INVERNO_APPROVED_TREE must be a full tree id'
echo "$trusted" | grep -Eqx '[0-9a-f]{64}' || refuse 'INVERNO_TRUSTED_SHA256 must be 64 lowercase hex'
base=$(cd "${1:?$usage}" && pwd -P) || refuse "$1 is not a folder"
# The shared files and releases/ are real paths, never links that alias somewhere else.
test -f "$base/shared/.env" && test ! -L "$base/shared/.env" || refuse 'shared/.env must be a regular file'
test -d "$base/shared/storage" && test ! -L "$base/shared/storage" || refuse 'shared/storage must be a folder'
test ! -L "$base/releases" || refuse 'releases/ is a link'
test -d "$base/releases" || mkdir "$base/releases" || refuse 'releases/ cannot be created'
test ! -e "$base/current.next" && test ! -L "$base/current.next" || refuse 'current.next already exists'
test -f "$artifact" || refuse "$artifact is not a file"
work="$base/releases/.staging-$$"
mkdir "$work" || refuse "$work already exists"
trap 'rm -rf "$work"' EXIT
trap 'exit 2' HUP INT TERM
# Verify a private copy, so the bytes checked are the bytes unpacked.
cp "$artifact" "$work/artifact.tar.gz"
test "$(sha256sum "$work/artifact.tar.gz" | cut -c1-64)" = "$trusted" || refuse 'the archive does not match the trusted digest'
test "$(cat "$artifact.sha256" 2>/dev/null)" = "$trusted  $(basename "$artifact")" || refuse 'the .sha256 file does not match the trusted digest'
# Only plain files and folders, with relative names that stay inside the release.
tar -tvzf "$work/artifact.tar.gz" > "$work/list" || refuse 'the archive cannot be listed'
! grep -qv '^[-d]' "$work/list" || refuse 'the archive holds a link or special file'
tar -tzf "$work/artifact.tar.gz" > "$work/names"
! grep -Eq '^/|(^|/)\.\.(/|$)' "$work/names" || refuse 'the archive holds an absolute or parent path'
mkdir "$work/release"
tar -xzf "$work/artifact.tar.gz" -C "$work/release" --no-same-owner
release="$work/release"
test -z "$(find "$release" ! -type f ! -type d)" || refuse 'the release holds a link or special file'
test -f "$release/RELEASE.json" && test -f "$release/SHA256SUMS" || refuse 'RELEASE.json or SHA256SUMS is missing'
identity=$(sed -n 's/^{"commit":"\([0-9a-f]\{40\}\)","tree":"\([0-9a-f]\{40\}\)",.*/\1 \2/p' "$release/RELEASE.json")
test "$identity" = "$approved $tree" || refuse "the release is ${identity:-unidentified}, not commit $approved tree $tree"
# SHA256SUMS lists exactly the files present, each with a matching digest.
! grep -Evq '^[0-9a-f]{64}  \./' "$release/SHA256SUMS" || refuse 'SHA256SUMS has an unexpected line'
cut -c67- "$release/SHA256SUMS" | LC_ALL=C sort > "$work/listed"
(cd "$release" && find . -type f ! -name SHA256SUMS | LC_ALL=C sort) > "$work/present"
cmp -s "$work/listed" "$work/present" || refuse 'the files present differ from SHA256SUMS'
(cd "$release" && sha256sum -c --quiet SHA256SUMS) || refuse 'a file in the release does not match SHA256SUMS'
# The only links: .env and storage, to the shared copies.
test ! -e "$release/.env" || refuse 'the release ships a .env'
rm -rf "$release/storage"
ln -s "$base/shared/storage" "$release/storage"
ln -s "$base/shared/.env" "$release/.env"
test "$(find "$release" -type l | LC_ALL=C sort)" = "$(printf '%s\n' "$release/.env" "$release/storage")" \
    && test "$(readlink "$release/.env")" = "$base/shared/.env" \
    && test "$(readlink "$release/storage")" = "$base/shared/storage" || refuse 'the shared links are not as intended'
name="$approved-$(date -u +%Y%m%dT%H%M%SZ)"
dest="$base/releases/$name"
test ! -e "$dest" && test ! -L "$dest" || refuse "releases/$name already exists"
mv -T "$release" "$dest" || refuse "releases/$name could not be created"
echo "Staged $dest"
# A probe that reports a gap or cannot run (exit not 0) blocks --switch: current stays as it was.
probe=0
(cd "$dest" && "$php" artisan ops:probe) || probe=$?
test "$probe" -eq 0 || echo 'The probe reported gaps: resolve each before switching.'
if [ "${3:-}" = --switch ]; then
    test "$probe" -eq 0 || refuse "the host probe failed (exit $probe); current is unchanged"
    grep -qx "APP_RELEASE=$approved" "$base/shared/.env" || refuse 'shared/.env must set APP_RELEASE to this commit first'
    ln -s "releases/$name" "$base/current.next"
    mv -T "$base/current.next" "$base/current"
    echo "current -> releases/$name"
fi
