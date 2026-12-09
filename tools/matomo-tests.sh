#!/usr/bin/env bash
#
# Missivus — send Matomo email through the Microsoft Graph API.
# @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
#
# Runs the plugin's PHPUnit suite with Matomo's own runner, `./console tests:run Missivus`, against a
# real Matomo checkout and a real database. Docker is the only dependency: it is what CI runs and
# what a developer runs on a laptop, so the two cannot drift.
#
#     tools/matomo-tests.sh <matomo-ref> <php-version> <db-image>
#     tools/matomo-tests.sh 5.14.3 8.3 mysql:8.0
#     tools/matomo-tests.sh 5.x-dev 8.6 mariadb:10.6
#
# <matomo-ref> is any tag or branch of matomo-org/matomo. The plugin is taken from the committed
# tree (`git archive`, default HEAD, override with MISSIVUS_TREE), never bind-mounted from the
# working copy, so a local credential file in the checkout can never reach a container.
#
# This is the Matomo 5 line's own copy. The 6.x-dev branch has its own too; neither is cherry-picked
# to the other.

set -euo pipefail

if [ $# -ne 3 ]; then
  echo "usage: $0 <matomo-ref> <php-version> <db-image>" >&2
  exit 2
fi

matomo_ref="$1"
php_version="$2"
db_image="$3"

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tree="${MISSIVUS_TREE:-HEAD}"
label="${MISSIVUS_TESTS_LABEL:-missivus-tests=1}"

work="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-tests.XXXXXX")"
net="missivus-tests-$$-$RANDOM"
php_image="missivus-tests-m5-php:$php_version"

cleanup() {
  docker rm -f "$net-db" >/dev/null 2>&1 || true
  docker network rm "$net" >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT

case "$db_image" in
  mariadb:*) db_env=MARIADB schema=Mariadb ;;
  mysql:*) db_env=MYSQL schema=Mysql ;;
  *) echo "Unsupported database image '$db_image' (expected mysql:* or mariadb:*)" >&2; exit 2 ;;
esac

echo "::group::Matomo $matomo_ref, PHP $php_version, $db_image"

# Never test on a PHP without the security fixes of 19 November 2026. Each supported branch maps to
# its first patched release; a branch that is not listed is refused. Pulled first, so that a stale
# local image cannot stand in for the current one.
case "$php_version" in
  8.3) php_patched=8.3.37 ;;
  8.4) php_patched=8.4.28 ;;
  8.5) php_patched=8.5.13 ;;
  8.6) php_patched=8.6.0 ;;
  *) echo "PHP $php_version is not a supported, patched branch (8.3, 8.4, 8.5, 8.6)" >&2; exit 2 ;;
esac
docker pull -q "php:$php_version-cli" >/dev/null

# Matomo at the requested ref, with its submodules (some bundled plugins live in them).
git -c advice.detachedHead=false clone -q --depth 1 --branch "$matomo_ref" --recurse-submodules --shallow-submodules \
  https://github.com/matomo-org/matomo.git "$work/matomo"
echo "Matomo $(git -C "$work/matomo" rev-parse --short HEAD) ($matomo_ref)"

# Matomo 5.0.0 has no Mariadb schema class and runs MariaDB with the Mysql one. Integration tests,
# which build a database, fail on the missing class otherwise.
if [ "$schema" = Mariadb ] && [ ! -f "$work/matomo/core/Db/Schema/Mariadb.php" ]; then
  schema=Mysql
  echo "Matomo $matomo_ref has no Mariadb schema: using Mysql on MariaDB"
fi

# The plugin, from the committed tree.
mkdir -p "$work/matomo/plugins/Missivus"
git -C "$repo_root" archive "$tree" | tar -x -C "$work/matomo/plugins/Missivus"
echo "Missivus $(git -C "$repo_root" rev-parse --short "$tree")"

# Matomo's dependencies including the dev ones, which is where PHPUnit comes from. Composer fetches
# GitHub-hosted packages through api.github.com, which rate-limits anonymous callers per IP; on CI
# the job's own read-only token lifts that. It reaches the container by name only (-e VAR without a
# value), so it never appears on a command line.
if [ -n "${GITHUB_TOKEN:-}" ]; then
  COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$GITHUB_TOKEN\"}}"
  export COMPOSER_AUTH
fi
docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e COMPOSER_AUTH \
  -v "$work/matomo:/app" -w /app composer:2 \
  install --no-interaction --no-progress --ignore-platform-reqs --quiet

# The PHP image Matomo's tests need: the official CLI image plus the two MySQL drivers, and
# mbstring where the image lacks it (php:8.6-cli does not bundle it; PHPUnit refuses to start
# without it).
docker build -q --label "$label" -t "$php_image" - >/dev/null <<EOF
FROM php:$php_version-cli
RUN set -e; \
    if ! php -m | grep -qx mbstring; then \
      apt-get update -qq && apt-get install -y -qq --no-install-recommends libonig-dev >/dev/null; \
      docker-php-ext-install -j"\$(nproc)" mbstring >/dev/null; \
    fi; \
    docker-php-ext-install -j"\$(nproc)" pdo_mysql mysqli >/dev/null
EOF

# Checked in the image the tests run in, not in the one it was built from: a cached build could lag.
php_running="$(docker run --rm "$php_image" php -r 'echo PHP_VERSION;')"
if ! docker run --rm "$php_image" php -r 'exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);' "$php_patched"; then
  echo "PHP $php_running is older than $php_patched, the first patched release of its branch" >&2
  exit 1
fi
echo "PHP $php_running (patched: $php_patched or later)"

# A throwaway database on a private network with no published port. Its password is generated
# here, lives only in the work directory, and is removed with it.
docker network create --label "$label" "$net" >/dev/null
db_password="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
printf '%s' "$db_password" > "$work/db-password"
chmod 644 "$work/db-password"

docker run -d --name "$net-db" --label "$label" --network "$net" --network-alias db \
  --tmpfs /var/lib/mysql:rw \
  -v "$work/db-password:/run/secrets/db-password:ro" \
  -e "${db_env}_ROOT_PASSWORD_FILE=/run/secrets/db-password" \
  "$db_image" >/dev/null

# Wait for the real server, over TCP: the entrypoint's bootstrap server listens on the socket only.
ready=false
for _ in $(seq 1 90); do
  if docker exec "$net-db" sh -c \
    'c=mysql; command -v mariadb >/dev/null && c=mariadb; $c -h127.0.0.1 -uroot -p"$(cat /run/secrets/db-password)" -e "SELECT 1" >/dev/null 2>&1'; then
    ready=true
    break
  fi
  sleep 2
done
if [ "$ready" != true ]; then
  echo "Database $db_image did not become ready" >&2
  docker logs "$net-db" 2>&1 | tail -20 >&2
  exit 1
fi
docker exec "$net-db" sh -c \
  'c=mysql; command -v mariadb >/dev/null && c=mariadb; $c -h127.0.0.1 -uroot -p"$(cat /run/secrets/db-password)" -N -e "SELECT CONCAT(\"Database \", VERSION())"' 2>/dev/null

cat > "$work/matomo/config/config.ini.php" <<EOF
; <?php exit; ?> DO NOT REMOVE THIS LINE
[database]
host = "db"
username = "root"
password = "$db_password"
dbname = "matomo_tests"
tables_prefix = ""
adapter = "PDO\MYSQL"
schema = "$schema"

[database_tests]
host = "db"
username = "root"
password = "$db_password"
dbname = "matomo_tests"
tables_prefix = ""
adapter = "PDO\MYSQL"
schema = "$schema"

[tests]
request_uri = "/"

[Development]
enabled = 1

[log]
log_writers[] = "file"
log_level = "info"
EOF

mkdir -p "$work/matomo/tmp"
echo "::endgroup::"

# MATOMO_REPORT_DEPRECATIONS: Matomo hides PHP deprecations from 8.4 on unless asked; ask.
#
# --ignore-warn: Matomo's console turns a successful command into exit 1 when anything in the
# console process itself logged a warning (core/Console.php). A Matomo release older than the PHP it
# runs on logs deprecations from its own code, and would fail this plugin's build for something it
# cannot fix. The tests run in a PHPUnit subprocess whose exit code is unaffected, and a warning that
# names this plugin's own files still fails the run below.
set +e
docker run --rm --user "$(id -u):$(id -g)" --network "$net" \
  -e MATOMO_REPORT_DEPRECATIONS=1 \
  -v "$work/matomo:/var/www/html" -w /var/www/html "$php_image" \
  sh -c 'php -v | head -1 && php -d memory_limit=768M ./console tests:run Missivus --ignore-warn' \
  | tee "$work/tests.out"
status=${PIPESTATUS[0]}
set -e

if [ "$status" -ne 0 ]; then
  echo "tests:run exited $status" >&2
  exit "$status"
fi

if grep -E '(WARNING|ERROR|Deprecated|Warning:|Notice:)' "$work/tests.out" | grep -q 'plugins/Missivus/'; then
  echo "Warnings or deprecations from plugins/Missivus/ were logged:" >&2
  grep -E '(WARNING|ERROR|Deprecated|Warning:|Notice:)' "$work/tests.out" | grep 'plugins/Missivus/' >&2
  exit 1
fi

# A run that finds nothing to execute exits 0. That is how this suite once passed while testing
# nothing (CHANGELOG 0.1.6), so an empty run is a failure here.
if grep -qE 'No tests executed|^OK \(0 tests' "$work/tests.out" || ! grep -qE '^OK \([1-9][0-9]* tests?' "$work/tests.out"; then
  echo "tests:run reported no executed tests" >&2
  exit 1
fi
