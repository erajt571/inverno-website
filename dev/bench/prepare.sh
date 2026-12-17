#!/bin/sh
# P5B B2 benchmark preparation (docs/p5b-performance.md 1.1). Run from the repository root in Git Bash
# after `docker compose -f dev/bench/bench.yaml up -d --build`. Synthetic keys and data only: the keys
# are generated here, written only into the bench volume's .env, and never printed.
# Needs the B2 fixture container (inverno-b2-dev) for the installed vendor tree and the build, and the
# authorised local-only prepared images under application/storage/app (never committed).
set -eu
export MSYS_NO_PATHCONV=1
compose="docker compose -f dev/bench/bench.yaml"
src=${BENCH_VENDOR_FROM:-inverno-b2-dev}
test -f AGENTS.md && test -f application/artisan || { echo 'run from the repository root'; exit 2; }
app=$($compose ps -q app)
load=$($compose ps -q load)
test -n "$app" && test -n "$load" || { echo 'bench stack is not running'; exit 2; }
test "$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$app")" = inverno-bench || exit 2

# 1. Code into the bench volume (no bind mount on the request path), then vendor and build from the
#    fixture container, which installed them from the same composer.lock and package-lock.json.
$compose exec -T app sh -c 'find /app -mindepth 1 -delete'
tar -C application -cf - --exclude=./node_modules --exclude=./vendor --exclude=./local-only \
  --exclude=./storage/framework --exclude=./storage/logs --exclude=./storage/app/private --exclude=./public/build \
  --exclude=./.env . | $compose exec -T app tar -xf - -C /app
docker exec "$src" tar -cf - -C /app vendor public/build | $compose exec -T app tar -xf - -C /app
$compose exec -T app sh -c 'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/private
  composer dump-autoload --optimize --no-interaction >/dev/null'

# 2. OPcache as a host would run it: no timestamp checks once warm.
$compose exec -T app sh -c 'cat > /usr/local/etc/php/conf.d/zz-bench.ini <<INI
opcache.enable=1
opcache.enable_cli=1
opcache.validate_timestamps=0
opcache.memory_consumption=128
opcache.max_accelerated_files=20000
memory_limit=128M
INI'

# 3. Synthetic keys and switches, written only inside the bench volume.
proxy=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$load")
case "$proxy" in *.*.*.*) ;; *) echo 'no generator address'; exit 2 ;; esac
$compose exec -T -e TRUSTED="$proxy" app sh -c '
  key() { php -r "echo \"base64:\".base64_encode(random_bytes(32));"; }
  {
    echo "APP_KEY=$(key)"
    echo "GUEST_COPY_KEY=$(key)"
    echo "LOOKUP_KEYS=$(php -r "echo require \"tests/lookupKeys.php\";")"
    echo "CHECKOUT_ENABLED=true"
    echo "CHECKOUT_ZONES={\"sample\":{\"example\":\"inside\",\"other\":\"outside\"}}"
    echo "GUEST_RESTORE_EPOCH=1"
    echo "TRUSTED_PROXIES=$TRUSTED"
    # Backup keys for the overlap run. The offline secret goes to its own file, never into .env.
    php -r "\$b = sodium_crypto_box_keypair(); \$s = sodium_crypto_sign_keypair();
      echo \"BACKUP_PUBLIC_KEY=\", base64_encode(sodium_crypto_box_publickey(\$b)), PHP_EOL;
      echo \"BACKUP_SIGNING_KEY=\", base64_encode(sodium_crypto_sign_secretkey(\$s)), PHP_EOL;
      echo \"BACKUP_VERIFY_KEY=\", base64_encode(sodium_crypto_sign_publickey(\$s)), PHP_EOL;
      file_put_contents(\"storage/bench-offline.key\", base64_encode(sodium_crypto_box_secretkey(\$b)));"
    echo "BACKUP_PATH=/app/storage/bench-backups"
  } > .env
  chmod 600 .env storage/bench-offline.key
  mkdir -p storage/bench-backups'

# 4. Fixture, then the production caches.
$compose exec -T app sh -c 'php artisan migrate:fresh -n >/dev/null
  php tests/edition.php --commerce | tail -1
  php artisan config:cache >/dev/null && php artisan route:cache >/dev/null && php artisan view:cache >/dev/null && php artisan event:cache >/dev/null'
echo "bench prepared; generator address $proxy is the only trusted proxy"
