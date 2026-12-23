#!/bin/sh
# P6 release artifact (docs/deployment.md). Builds one reviewed commit, never the working tree:
#   sh dev/release.sh <commit>
# Run from the repository root (Git Bash or any POSIX shell with Git and Docker). The commit's
# application folder is streamed into the pinned build image (dev/Dockerfile: PHP 8.4.28, Node
# 24.24.0, npm 11.21.3) with no bind mount, built there with the locked dependencies and no
# development packages, and streamed back as one archive under local-only/releases/. Nothing is
# uploaded, deployed or activated. No key, .env, storage content, test or private asset is included.
set -eu
test -f AGENTS.md && test -f application/artisan || { echo 'run from the repository root'; exit 2; }
commit=$(git rev-parse --verify "${1:?usage: sh dev/release.sh <commit>}^{commit}")
tree=$(git rev-parse "$commit^{tree}")
name="inverno-$(printf %.12s "$commit")"
out=local-only/releases
mkdir -p "$out"
trap 'rm -f "$out/$name.tar.gz.partial"' EXIT
test ! -e "$out/$name.tar.gz" || { echo "$out/$name.tar.gz already exists"; exit 2; }
image=$(docker build -q dev)
git archive --format=tar "$commit" application | docker run --rm -i -e COMMIT="$commit" -e TREE="$tree" "$image" sh -c '
set -eu
mkdir -p /build && tar -x -C /build && cd /build/application
test "$(php -r "echo PHP_VERSION;")" = 8.4.28 && test "$(node -v)" = v24.24.0 && test "$(npm -v)" = 11.21.3
composer validate --strict >&2
composer install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader --classmap-authoritative >&2
composer check-platform-reqs --no-dev >&2
composer audit --locked --no-dev >&2
npm ci --ignore-scripts >&2
npm audit --omit=dev --audit-level=moderate >&2
npm run build >&2
# Build-time only, or never on a server.
rm -rf node_modules tests local-only .phpunit.cache phpstan.neon tsconfig.json
find . -name ".env*" ! -name "*.example" -exec rm -f {} +
test -z "$(find storage -type f ! -name .gitignore)"
mkdir -p storage/app/private storage/framework/views storage/framework/cache storage/logs bootstrap/cache
printf "{\"commit\":\"%s\",\"tree\":\"%s\",\"php\":\"%s\",\"node\":\"%s\",\"composer_lock\":\"%s\",\"package_lock\":\"%s\"}\n" \
  "$COMMIT" "$TREE" "$(php -r "echo PHP_VERSION;")" "$(node -v)" "$(sha256sum composer.lock | cut -c1-64)" "$(sha256sum package-lock.json | cut -c1-64)" > RELEASE.json
find . -type f ! -name SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum > SHA256SUMS
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime=@0 -czf - .
' > "$out/$name.tar.gz.partial"
mv "$out/$name.tar.gz.partial" "$out/$name.tar.gz"
# Two spaces, as the installer expects: Git Bash marks binary files with an asterisk instead.
printf '%s  %s\n' "$(sha256sum "$out/$name.tar.gz" | cut -c1-64)" "$name.tar.gz" > "$out/$name.tar.gz.sha256"
echo "Release $name for commit $commit (tree $tree):"
cat "$out/$name.tar.gz.sha256"
