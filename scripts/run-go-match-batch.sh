#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEFAULT_HISTORY="$ROOT/.gm-calibration/go-match-calibration.jsonl"
if [[ ! -w "$ROOT" ]]; then
    DEFAULT_HISTORY="/tmp/gold-manager-calibration-${UID}/go-match-calibration.jsonl"
fi
HISTORY="${GM_CALIBRATION_HISTORY:-$DEFAULT_HISTORY}"

if [[ "${1:-}" == "summary" ]]; then
    exec php "$ROOT/scripts/summarize-go-match-batches.php" "${2:-$HISTORY}"
fi

MATCHES="${1:-100}"
THRESHOLD="${2:-}"
SEED="${3:-0}"
shift $(( $# > 3 ? 3 : $# ))

if ! [[ "$MATCHES" =~ ^[0-9]+$ ]] || (( MATCHES < 100 )); then
    echo "matches must be an integer >= 100" >&2
    exit 2
fi

cd "$ROOT"
mkdir -p "$(dirname "$HISTORY")"

ARGS=(-matches "$MATCHES" -seed "$SEED" -format json)
if [[ -n "$THRESHOLD" ]]; then
    ARGS+=(-threshold "$THRESHOLD")
fi
ARGS+=("$@")

if JSON="$(docker compose exec -T worker-go ./batch-sim "${ARGS[@]}" 2>/dev/null)"; then
    :
else
    GO_BIN="${GO_BIN:-/usr/local/go/bin/go}"
    if [[ ! -x "$GO_BIN" ]]; then
        GO_BIN="$(command -v go || true)"
    fi
    if [[ -z "$GO_BIN" ]]; then
        echo "batch-sim unavailable: rebuild worker-go with docker compose build worker-go" >&2
        exit 1
    fi
    JSON="$(cd "$ROOT/worker-go" && "$GO_BIN" run ./cmd/batch-sim "${ARGS[@]}")"
fi

printf '%s\n' "$JSON" >> "$HISTORY"

JSON_PAYLOAD="$JSON" HISTORY_PATH="$HISTORY" php -r '
$d = json_decode((string) getenv("JSON_PAYLOAD"), true, 512, JSON_THROW_ON_ERROR);
$c = $d["config"];
printf(
    "Go batch %d | threshold %.3f | seed %s | avg %.3f | 0-0 %.1f%% | draw %.1f%% | 6+ %.1f%% | H/D/A %.1f/%.1f/%.1f%%\n",
    $c["matches"], $c["threshold"], (string) $c["seed"], $d["average_goals"],
    $d["nil_nil_percent"], $d["draw_percent"], $d["six_plus_percent"],
    $d["home_win_percent"], $d["draw_percent"], $d["away_win_percent"]
);
printf(
    "Lanes L/C/R %.1f/%.1f/%.1f%% | saved: %s\n",
    $d["lane_percent"]["l"], $d["lane_percent"]["c"], $d["lane_percent"]["r"],
    (string) getenv("HISTORY_PATH")
);
printf(
    "Home L/C/R %.1f/%.1f/%.1f%% | Away L/C/R %.1f/%.1f/%.1f%%\n",
    $d["home_lane_percent"]["l"], $d["home_lane_percent"]["c"], $d["home_lane_percent"]["r"],
    $d["away_lane_percent"]["l"], $d["away_lane_percent"]["c"], $d["away_lane_percent"]["r"]
);
'
