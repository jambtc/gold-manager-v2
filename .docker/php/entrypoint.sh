#!/bin/bash
set -euo pipefail

wait_for_db() {
  local host="${DB_HOST:-mariadb}"
  local port="${DB_PORT:-3306}"
  echo "[entrypoint] Waiting for database ${host}:${port}..."
  local attempts=0
  until php -r "exit(@fsockopen('${host}', ${port}) ? 0 : 1);" >/dev/null 2>&1; do
    sleep 1
    attempts=$((attempts+1))
    if [ $attempts -ge 120 ]; then
      echo "[entrypoint] Warning: database ${host}:${port} still unreachable after ${attempts}s" >&2
      break
    fi
  done
}

run_migrations() {
  if [ "${GM_SKIP_MIGRATIONS:-0}" = "1" ]; then
    echo "[entrypoint] GM_SKIP_MIGRATIONS=1 - skipping (another container runs them)."
    return
  fi
  echo "[entrypoint] Running database migrations..."
  php /var/www/html/yii migrate/up --interactive=0 || echo "[entrypoint] Migration run failed (maybe DB not ready)."
}

should_seed() {
  php -r '
    $host=getenv("DB_HOST") ?: "mariadb";
    $port=getenv("DB_PORT") ?: "3306";
    $db=getenv("DB_NAME") ?: "gold_manager";
    $user=getenv("DB_USER") ?: "root";
    $pass=getenv("DB_PASSWORD") ?: "";
    try {
      $pdo = new PDO("mysql:host={$host};port={$port};dbname={$db}", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $count = (int)$pdo->query("SELECT COUNT(*) FROM team")->fetchColumn();
      echo $count === 0 ? "yes" : "no";
    } catch (Throwable $e) {
      fwrite(STDERR, "[entrypoint] seed check failed: {$e->getMessage()}\n");
      echo "error";
    }
  '
}

run_seed_once() {
  if [ "${GM_DISABLE_AUTO_SEED:-0}" = "1" ]; then
    return
  fi
  local result
  result=$(should_seed)
  if [ "$result" = "yes" ]; then
    echo "[entrypoint] Seeding world (first run)..."
    php /var/www/html/yii game/seed || echo "[entrypoint] World seed attempt failed (maybe already seeded)."
  fi
}

enrich_names_async() {
  if [ "${GM_DISABLE_NAME_ENRICHMENT:-0}" = "1" ]; then
    return
  fi
  # Check the configured Ollama is reachable; the short timeout keeps a remote outage from delaying startup.
  if ! php -r '
    $url = parse_url(getenv("GM_LLM_ENDPOINT") ?: "http://ollama:11434");
    $port = $url["port"] ?? ((($url["scheme"] ?? "") === "https") ? 443 : 80);
    exit(@fsockopen($url["host"] ?? "", $port, $code, $message, 5) ? 0 : 1);
  ' >/dev/null 2>&1; then
    echo "[entrypoint] Ollama not reachable — skipping name enrichment."
    return
  fi
  # Check if names DB is already enriched (>100 rows means LLM already ran)
  local count
  count=$(php -r '
    $host=getenv("DB_HOST") ?: "mariadb";
    $db=getenv("DB_NAME") ?: "gold_manager";
    $user=getenv("DB_USER") ?: "root";
    $pass=getenv("DB_PASSWORD") ?: "";
    try {
      $pdo = new PDO("mysql:host={$host};dbname={$db}", $user, $pass);
      echo (int)$pdo->query("SELECT COUNT(*) FROM name_first WHERE nationality != '"'"'ITA'"'"'")->fetchColumn();
    } catch (Throwable $e) { echo 0; }
  ')
  if [ "${count:-0}" -gt 100 ]; then
    echo "[entrypoint] Name DB already enriched (${count} non-ITA rows) — skipping."
    return
  fi
  echo "[entrypoint] Starting LLM name enrichment in background..."
  nohup php /var/www/html/yii generate-names/run --count=60 \
    > /var/www/html/runtime/logs/name-enrichment.log 2>&1 &
}

PROJECT_ROOT="/var/www/html"
APP_DIR="$PROJECT_ROOT"

cd "$APP_DIR"

if [ -f composer.json ]; then
  if [ ! -f vendor/autoload.php ]; then
    echo "[entrypoint] Installing PHP dependencies via Composer..."
    composer install --no-interaction --prefer-dist --optimize-autoloader
  else
    echo "[entrypoint] Composer dependencies already present."
  fi
else
  echo "[entrypoint] composer.json not found in $APP_DIR — skipping composer install." >&2
fi

for dir in runtime runtime/cache runtime/logs web/assets; do
  mkdir -p "$dir"
  chown -R www-data:www-data "$dir"
  if [ "$dir" = "runtime" ]; then
    # Keep the development signing secret private across container restarts.
    find "$dir" -path runtime/cookie-validation.key -prune -o -exec chmod 775 {} +
  else
    chmod -R 775 "$dir"
  fi
  echo "[entrypoint] Ensured writable $APP_DIR/$dir"
done

# Validate web secrets before database migrations, seeding or other side effects.
if [ $# -eq 0 ] || [ "$1" = "php-fpm" ]; then
  php -r '
    require "vendor/autoload.php";
    require "vendor/yiisoft/yii2/Yii.php";
    require "components/CookieValidationKey.php";
    require "components/WebEnvironment.php";
    $key = getenv("COOKIE_VALIDATION_KEY");
    try {
      $environment = getenv("YII_ENV");
      $debug = getenv("YII_DEBUG");
      $profile = \app\components\WebEnvironment::resolve(
        $environment === false ? null : $environment,
        $debug === false ? null : $debug
      );
      \app\components\CookieValidationKey::resolve(
        $key === false ? null : $key,
        $profile["environment"],
        getcwd() . "/runtime/cookie-validation.key"
      );
    } catch (\yii\base\InvalidConfigException|\InvalidArgumentException $error) {
      fwrite(STDERR, "[entrypoint] " . $error->getMessage() . PHP_EOL);
      exit(1);
    }
  '
fi

wait_for_db
run_migrations
run_seed_once
enrich_names_async

cd "$PROJECT_ROOT"
if [ $# -eq 0 ]; then
  set -- php-fpm
fi
exec "$@"
