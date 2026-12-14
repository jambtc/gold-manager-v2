#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
endpoint="$(docker context inspect --format '{{.Endpoints.docker.Host}}')"
if [[ "${DOCKER_HOST:-$endpoint}" != unix://* ]]; then
    echo 'Local Docker socket required.' >&2
    exit 1
fi
umask 077
name="$(docker compose exec -T php php -r '$n="stream-access.".bin2hex(random_bytes(8)); if (!mkdir("/var/www/html/runtime/".$n,0700)) {exit(1);} echo $n;')"
cleanup() {
    docker compose exec -T php php -r '
        if (!preg_match("/^stream-access\.[a-f0-9]{16}$/D",$argv[1])) {exit(1);}
        $p="/var/www/html/runtime/".$argv[1];
        if (is_file($p."/session.json")) {unlink($p."/session.json");}
        rmdir($p);
    ' "$name"
}
trap cleanup EXIT
directory="$PWD/runtime/$name"
container_output="/var/www/html/runtime/$name/session.json"
docker exec --env-file .env -e "GM_STREAM_E2E_OUTPUT=$container_output" gold-manager-v2-php \
    php /var/www/html/tests/integration/stream-access-session.php
docker compose run --rm --no-deps --entrypoint go \
    -v "$PWD/worker-go:/app:ro" -v "$directory/session.json:/run/gm-stream-session.json:ro" \
    -e GM_STREAM_E2E_SESSION_FILE=/run/gm-stream-session.json -e GOCACHE=/tmp/gm-stream-go-cache \
    worker-go test -race ./stream -run '^TestStreamAccessLocalE2E$' -count=1 -v
