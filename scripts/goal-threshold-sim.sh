#!/usr/bin/env bash
# SIP-0319 phase 4: measure GM_GOAL_THRESHOLD on the real squads, LOCAL ONLY.
#
# Usage: scripts/goal-threshold-sim.sh ["2.0 2.1"] [fixtures=200] [seed=319]
#
# For every threshold it rebuilds a throw-away copy of the local database
# (gold_manager_sim: squads, players, formations, fixtures; heavy logs copied
# without data), replays the most recent finished league fixtures (pairings and
# weather as played, squads and line-ups as they are today) in instant mode with
# the Go engine, and prints one JSON line per
# threshold (average goals, 0-0, 6+, H/D/A, histogram). Every threshold starts
# from the same copy, so the runs are comparable. The copy is dropped at the end.
# The game database is never written: the worker refuses any database whose name
# does not end in "_sim", and runs with the LLM switched off.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
THRESHOLDS="${1:-2.0 2.1}"
FIXTURES="${2:-200}"
SEED="${3:-319}"
DB_CONTAINER="gold-manager-v2-db"
SIM_DB="gold_manager_sim"

if ! [[ "$FIXTURES" =~ ^[0-9]+$ ]] || (( FIXTURES < 1 || FIXTURES > 2000 )); then
    echo "fixtures must be an integer between 1 and 2000" >&2
    exit 2
fi
if ! [[ "$SEED" =~ ^[0-9]+$ ]]; then
    echo "seed must be a non-negative integer" >&2
    exit 2
fi
for t in $THRESHOLDS; do
    if ! [[ "$t" =~ ^[0-9]+(\.[0-9]+)?$ ]]; then
        echo "invalid threshold: $t" >&2
        exit 2
    fi
done
if ! docker inspect "$DB_CONTAINER" >/dev/null 2>&1; then
    echo "local database container $DB_CONTAINER not found: this tool runs only on the local stack" >&2
    exit 1
fi

# Tables copied without rows: logs and history the engine does not read for a match.
SKIP_DATA=(training_log orchestrator_run orchestrator_event training_snapshot training_tactic_log
           news_item notification_delivery moderation_event)

db_sh() { docker exec -i "$DB_CONTAINER" sh -c "$1"; }

cleanup() {
    db_sh 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS '"$SIM_DB"'" 2>/dev/null;
           mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "REVOKE ALL PRIVILEGES ON '"$SIM_DB"'.* FROM \`$MYSQL_USER\`@\`%\`" 2>/dev/null;
           rm -f /tmp/gm_sim_schema.sql /tmp/gm_sim_data.sql' || true
}
trap cleanup EXIT

cd "$ROOT"
echo "Building the worker image with the goal-measure command..." >&2
docker compose build -q worker-go >&2

echo "Dumping the local database (heavy logs without rows)..." >&2
IGNORE=""
for t in "${SKIP_DATA[@]}"; do IGNORE+=" --ignore-table=\$MYSQL_DATABASE.$t"; done
db_sh 'mariadb-dump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --no-data --skip-triggers "$MYSQL_DATABASE" > /tmp/gm_sim_schema.sql &&
       mariadb-dump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --no-create-info --skip-triggers'"$IGNORE"' "$MYSQL_DATABASE" > /tmp/gm_sim_data.sql'

for t in $THRESHOLDS; do
    echo "Threshold $t: rebuilding $SIM_DB and replaying $FIXTURES league fixtures..." >&2
    db_sh 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS '"$SIM_DB"'; CREATE DATABASE '"$SIM_DB"' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON '"$SIM_DB"'.* TO \`$MYSQL_USER\`@\`%\`" &&
           mysql -uroot -p"$MYSQL_ROOT_PASSWORD" '"$SIM_DB"' < /tmp/gm_sim_schema.sql &&
           mysql -uroot -p"$MYSQL_ROOT_PASSWORD" '"$SIM_DB"' < /tmp/gm_sim_data.sql'
    docker compose run --rm --no-deps -T \
        -e DB_NAME="$SIM_DB" -e GM_GOAL_THRESHOLD="$t" -e GM_LLM_ENABLED=0 \
        worker-go ./worker goal-measure -fixtures "$FIXTURES" -seed "$SEED" 2>/dev/null | tail -n 1
done
