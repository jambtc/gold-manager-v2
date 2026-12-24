#!/usr/bin/env bash
# SIP-0105: Pre-push Go engine calibration check.
#
# Runs the Go calibration tests automatically when the Go engine changes.
#
# Until SIP-0319, this also required components/MatchEngine.php to change in
# the same push whenever worker-go/engine/match.go did. That 1:1 rule assumed
# every competition type ran on both engines; since SIP-0319 youth fixtures
# are played by Go alone, a Go-only engine change is now expected and the
# rule was removed (confirmed with Sergio, 2026-12-24).
set -euo pipefail

ROOT="$(git rev-parse --show-toplevel)"
cd "${ROOT}"

GO_ENGINE="worker-go/engine/match.go"

if git rev-parse --verify "@{upstream}" >/dev/null 2>&1; then
  RANGE="@{upstream}..HEAD"
else
  if git rev-parse --verify HEAD~1 >/dev/null 2>&1; then
    RANGE="HEAD~1..HEAD"
  else
    echo "[parity] No previous commit available. Skip."
    exit 0
  fi
fi

CHANGED="$(git diff --name-only "${RANGE}" || true)"
GO_CHANGED=0

if echo "${CHANGED}" | grep -qx "${GO_ENGINE}"; then
  GO_CHANGED=1
fi

if [[ "${GO_CHANGED}" -eq 1 ]]; then
  echo "[parity] Go engine changed — running calibration tests..."
  GO_BIN="${GOPATH:-/usr/local/go}/bin/go"
  if [[ ! -x "${GO_BIN}" ]]; then
    GO_BIN="$(which go 2>/dev/null || echo '')"
  fi
  if [[ -z "${GO_BIN}" ]]; then
    echo "[parity] WARN: go binary not found. Skipping Go test run."
  else
    cd "${ROOT}/worker-go"
    if ! "${GO_BIN}" test ./engine/... -run "TestBatch|TestSetPiece|TestKickoff|TestStanding" -count=1 2>&1; then
      echo "[parity] ERROR: Go engine calibration tests failed. Fix before pushing."
      exit 1
    fi
    cd "${ROOT}"
    echo "[parity] Go calibration tests passed."
  fi

  echo ""
  echo "[parity] REMINDER: Go engine changed. Please also verify the PHP engine:"
  echo "  docker exec -w /var/www/html gold-manager-v2-php php -d memory_limit=512M yii game/batch-friendly 30 1"
  echo "  Target: avg-goals 2.0–4.5, 0-0 4–12%"
fi

echo "[parity] OK."
