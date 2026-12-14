#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
GO_BIN="${GO_BIN:-/usr/local/go/bin/go}"
stage="${1:-finalization}"
test_package=./engine
case "$stage" in
    finalization) test_name=TestFinalizationIsolatedDatabase ;;
    shootout) test_name=TestShootoutIsolatedDatabase ;;
    scheduler) test_name=TestSchedulerIsolatedDatabase; test_package=. ;;
    *) echo 'Expected finalization, shootout or scheduler' >&2; exit 1 ;;
esac
endpoint="$(docker context inspect --format '{{.Endpoints.docker.Host}}')"
if [[ "${DOCKER_HOST:-$endpoint}" != unix://* ]]; then
    echo 'Local Docker socket required; remote engines are forbidden.' >&2
    exit 1
fi
database="gold_manager_sip286_e2e_$(date +%s)$$"
cleanup() {
    docker compose exec -T mariadb sh -ec '
        export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
        mariadb -uroot -e "REVOKE ALL PRIVILEGES ON \`$1\`.* FROM '\''gm_user'\''@'\''%'\''; DROP DATABASE \`$1\`"
    ' sh "$database" >/dev/null
}
docker compose exec -T mariadb sh -ec '
    export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
    mariadb -uroot -e "CREATE DATABASE \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON \`$1\`.* TO '\''gm_user'\''@'\''%'\''"
' sh "$database"
trap cleanup EXIT
docker compose exec -T mariadb sh -ec '
    export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
    mariadb-dump -uroot --no-data --skip-comments "$MYSQL_DATABASE" | mariadb -uroot "$1"
' sh "$database"
fixture="$(docker compose exec -T -e DB_NAME_TEST="$database" -e GM_SIP286_E2E_STAGE="$stage" php php tests/integration/sip286-seed.php)"
export GM_SIP286_E2E_FIXTURE_ID="$(docker compose exec -T php php -r '$v=json_decode($argv[1],true,512,JSON_THROW_ON_ERROR); echo (int)$v["fixture_id"];' "$fixture")"
db_ip="$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' gold-manager-v2-db)"
export GM_SIP286_E2E_DSN="$(docker compose exec -T php php -r '$c=require "/var/www/html/config/test_db.php"; echo $c["username"].":".$c["password"]."@tcp(".$argv[1].":3306)/".$argv[2]."?parseTime=true";' "$db_ip" "$database")"
cd worker-go
"$GO_BIN" test -race "$test_package" -run "^${test_name}$" -count=1 -v
