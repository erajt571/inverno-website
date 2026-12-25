#!/bin/sh
# Installs one built release on a simulated shared host, exactly as docs/deployment.md says, and checks
# it. Local and synthetic only, throwaway containers. From the repository root (Git Bash or POSIX):
#   sh dev/release.sh <commit> && sh dev/shared-host/run.sh <commit>
# Simulated limits: one ordinary account, Apache with PHP-FPM, no FFmpeg, no pcntl, process functions
# disabled, the PHP limits cPanel starts with, cron as the only background mechanism, three limited
# database users, and MariaDB's binary log on. It says nothing about a real provider.
set -eu
export MSYS_NO_PATHCONV=1
commit=$(git rev-parse --verify "${1:?usage: sh dev/shared-host/run.sh <commit>}^{commit}")
tree=$(git rev-parse "$commit^{tree}")
name="inverno-$(printf %.12s "$commit")"
archive="local-only/releases/$name.tar.gz"
test -f "$archive"
trusted=$(sha256sum "$archive" | cut -c1-64)
net=inverno-host-sim web=inverno-host-sim-web sql=inverno-host-sim-sql
clean() { docker rm -f "$web" "$sql" >/dev/null 2>&1 || true; docker network rm "$net" >/dev/null 2>&1 || true; }
clean
test "${KEEP:-}" = 1 || trap clean EXIT
image=$(docker build -q dev/shared-host)
docker network create "$net" >/dev/null
docker run -d --name "$sql" --network "$net" --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=local-dummy -e MARIADB_DATABASE=account_inverno \
    "$(sed -n 's/^ *image: \(mariadb:.*\)/\1/p' compose.yaml)" --log-bin=ON --log-bin-trust-function-creators=OFF >/dev/null
docker run -d --name "$web" --network "$net" "$image" >/dev/null
root() { docker exec -i "$sql" mariadb -h127.0.0.1 -uroot -plocal-dummy "$@" 2>/dev/null; }
for i in $(seq 1 90); do root -e 'SELECT 1' account_inverno >/dev/null && break; sleep 1; done
root <<'SQL'
CREATE USER account_app@'%' IDENTIFIED BY 'local-dummy', account_backup@'%' IDENTIFIED BY 'local-dummy', account_migrate@'%' IDENTIFIED BY 'local-dummy';
GRANT SELECT, INSERT, UPDATE, DELETE ON `account\_inverno`.* TO account_app@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON `account\_inverno`.* TO account_backup@'%';
GRANT ALL PRIVILEGES ON `account\_inverno`.* TO account_migrate@'%';
SQL
as() { docker exec -i -u account -w /home/account "$web" sh -euc "$1"; }
check() { echo "ok: $1"; }
fail() { echo "FAIL: $1"; exit 1; }
as 'mkdir -p inverno/shared/storage/app/private inverno/shared/storage/framework/views inverno/shared/storage/framework/cache inverno/shared/storage/logs backups && chmod 700 backups inverno/shared'
docker cp "$archive" "$web:/home/account/$name.tar.gz"
docker cp dev/install-release.sh "$web:/home/account/install-release.sh"
docker cp "$archive.sha256" "$web:/home/account/$name.tar.gz.sha256"
docker exec "$web" sh -c 'chown account: /home/account/*'
as 'php -r '\''
$k = fn () => "base64:".base64_encode(random_bytes(32)); $box = sodium_crypto_box_keypair(); $sign = sodium_crypto_sign_keypair();
$set = ["APP_RELEASE" => $argv[1], "SHOP_HOST" => "shop.test", "STUDIO_HOST" => "studio.shop.test", "APP_KEY" => $k(), "INTEGRITY_KEY" => $k(), "LOOKUP_KEYS" => "1:".$k(), "GUEST_COPY_KEY" => $k(),
 "DB_HOST" => $argv[2], "DB_PASSWORD" => "local-dummy", "BACKUP_DB_PASSWORD" => "local-dummy", "BACKUP_PATH" => "/home/account/backups", "BACKUP_ENABLED" => "true", "BACKUP_MIN_FREE_MB" => "0",
 "BACKUP_PUBLIC_KEY" => base64_encode(sodium_crypto_box_publickey($box)), "BACKUP_SIGNING_KEY" => base64_encode(sodium_crypto_sign_secretkey($sign)),
 "BACKUP_COPY_ENDPOINT" => "https://".str_repeat("0", 32).".r2.cloudflarestorage.com", "BACKUP_COPY_BUCKET" => "inverno-backups", "BACKUP_COPY_KEY_ID" => "synthetic", "BACKUP_COPY_SECRET" => "synthetic"];
$env = stream_get_contents(STDIN);
foreach ($set as $name => $value) { $env = preg_replace("/^$name=.*$/m", "$name=".addcslashes($value, "\\\\\$"), $env, 1, $n); $n === 1 || exit(3); }
file_put_contents("inverno/shared/.env", $env); chmod("inverno/shared/.env", 0600);'\'" $commit $sql" < application/.env.production.example
install() { as "INVERNO_APPROVED_COMMIT=$commit INVERNO_APPROVED_TREE=$tree INVERNO_TRUSTED_SHA256=$trusted sh install-release.sh inverno $name.tar.gz ${1:-}"; }

echo '== Stage. MariaDB as it comes: the probe reports both settings to change, and migrations stop'
install > /tmp/host-sim.log 2>&1 || { cat /tmp/host-sim.log; fail stage; }
grep -E '^(ok|gap|check) ' /tmp/host-sim.log
test "$(grep -c '^gap ' /tmp/host-sim.log)" = 2 && grep -q '^gap .*log_bin_trust_function_creators is off' /tmp/host-sim.log && grep -q '^gap .*db-collation' /tmp/host-sim.log || fail 'exactly two gaps were expected'
staged='cd inverno/releases/* && '
as "$staged DB_USERNAME=account_migrate DB_PASSWORD=local-dummy php artisan migrate --force" > /tmp/host-sim.log 2>&1 && fail 'migrated without the setting' || grep -q 1419 /tmp/host-sim.log || fail 'expected error 1419'
check 'the probe names the setting before MariaDB refuses with 1419'
root -e 'SET GLOBAL log_bin_trust_function_creators = ON; DROP DATABASE account_inverno; CREATE DATABASE account_inverno CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
echo '== Migrate with the migration user, then switch'
as "$staged DB_USERNAME=account_app DB_PASSWORD=local-dummy php artisan migrate --force" >/dev/null 2>&1 && fail 'the website user could change the schema' || check 'the website user cannot change the schema'
as "$staged DB_USERNAME=account_migrate DB_PASSWORD=local-dummy php artisan migrate --force" | tail -2
install --switch > /tmp/host-sim.log 2>&1 || { cat /tmp/host-sim.log; fail switch; }
tail -1 /tmp/host-sim.log
as 'cd inverno/current && php artisan config:cache' >/dev/null

echo '== Web'
get() { docker exec "$web" curl -sk --resolve '*:443:127.0.0.1' --resolve '*:80:127.0.0.1' "$@"; }
code() { get -o /dev/null -w '%{http_code}' "$@"; }
want() { got=$(code "$2"); test "$got" = "$1" || fail "$2 answered $got, expected $1"; check "$2 $1"; }
want 200 https://shop.test/health
want 200 https://shop.test/
want 200 https://studio.shop.test/sign-in
want 404 https://studio.shop.test/shop
want 301 http://shop.test/shop
test "$(get -o /dev/null -w '%{redirect_url}' 'https://www.shop.test/shop?q=a')" = 'https://shop.test/shop?q=a' || fail 'www redirect'
for hidden in /.env /.htaccess /.user.ini /../.env /storage/logs/inverno.log /artisan /RELEASE.json /composer.json /build/; do
    got=$(code --path-as-is "https://shop.test$hidden"); case $got in 403|404|400) ;; *) fail "$hidden answered $got";; esac
done
check 'configuration, sources, logs and folder lists are not served'
asset=$(get https://shop.test/ | grep -o '/build/assets/[^"]*\.js' | head -1)
get -D - -o /dev/null -H 'Accept-Encoding: gzip' "https://shop.test$asset" > /tmp/host-sim.log
grep -qi 'cache-control: public, max-age=31536000, immutable' /tmp/host-sim.log && grep -qi 'content-encoding: gzip' /tmp/host-sim.log || { cat /tmp/host-sim.log; fail 'asset headers'; }
check 'built assets are cached and compressed'
get https://shop.test/checkout | grep -qi 'checkout is' || fail 'the closed checkout page'
check 'checkout is closed'
as 'printf "<?php echo ini_get(\"post_max_size\"), \" \", ini_get(\"memory_limit\"), \" \", ini_get(\"opcache.revalidate_path\"), \" \", strlen(file_get_contents(\"php://input\"));" > inverno/current/public/limits.php'
docker exec "$web" sh -c 'head -c 8388608 /dev/zero > /tmp/8m'
got=$(get -H 'Content-Type: video/mp4' --data-binary @/tmp/8m https://shop.test/limits.php)
as 'rm inverno/current/public/limits.php'
test "$got" = '16M 128M 1 8388608' || fail "website limits: $got"
check 'the website accepts an 8 MB body'

echo '== Cron, with every process function disabled'
cron() { as 'cd inverno/current && php artisan ops:cron' > /tmp/host-sim.log 2>&1; }
cron && fail 'the synthetic bucket cannot be reached, so the copy had to fail' || grep -q 'copy failed' /tmp/host-sim.log || { cat /tmp/host-sim.log; fail cron; }
grep -q 'prune failed\|backup failed' /tmp/host-sim.log && fail 'a job failed' || check 'cleanup and backup ran; the unreachable copy was reported'
cron || fail 'the second run repeated a job'
test "$(as 'ls backups | wc -l')" = 1 || fail 'expected one backup'
check 'nothing ran twice'
as 'cd inverno/current && php artisan ops:status' | sed 's/^/   /' || true
test "$(as 'ls inverno/shared/storage/logs | grep -c "^inverno-.*\.log$"')" = 1 || fail 'no log file'
check 'the log is a private file in shared storage'

echo "== A second release, then a rollback: PHP follows the changed link within its 2 minutes"
where() { get https://shop.test/where.php; }
mark() { as "printf \"<?php echo __DIR__;\" > inverno/$1/public/where.php"; }
# Requests go on meanwhile, as they would on a busy site, so no idle process is replaced.
follows() {
    from=$(date +%s)
    while test "$(where)" != "/home/account/inverno/$1/public"; do
        test $(($(date +%s) - from)) -le 125 || fail "still serving $(where)"
        sleep 2
    done
    check "$2 after $(($(date +%s) - from)) s"
}
first=$(as "readlink inverno/current")
mark "$first"
follows "$first" "first release answers"
install --switch > /tmp/host-sim.log 2>&1 || { cat /tmp/host-sim.log; fail "second switch"; }
second=$(as "readlink inverno/current")
test "$first" != "$second" || fail "not a new folder"
mark "$second"
follows "$second" "second release answers"
as "ln -s $first inverno/current.next && mv -T inverno/current.next inverno/current"
follows "$first" "first release answers again"
as "rm inverno/$first/public/where.php inverno/$second/public/where.php"
want 200 https://shop.test/health
echo "Simulated shared host passed for commit $commit. This is not evidence about a real provider."
