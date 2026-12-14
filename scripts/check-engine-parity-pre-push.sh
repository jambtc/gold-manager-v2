#!/usr/bin/env bash
# SIP-0105: Pre-push engine parity and calibration check.
#
# 1. Errors if only one of (PHP engine / Go engine) changed in the push range.
# 2. When the Go engine changes, runs the Go calibration tests automatically.
# 3. Prints a reminder to run PHP batch when either engine changes.
set -euo pipefail

ROOT="$(git rev-parse --show-toplevel)"
cd "${ROOT}"

PHP_ENGINE="components/MatchEngine.php"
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
PHP_CHANGED=0
GO_CHANGED=0

if echo "${CHANGED}" | grep -qx "${PHP_ENGINE}"; then
  PHP_CHANGED=1
fi
if echo "${CHANGED}" | grep -qx "${GO_ENGINE}"; then
  GO_CHANGED=1
fi

if [[ "${PHP_CHANGED}" -ne "${GO_CHANGED}" ]]; then
  echo "[parity] ERROR: engine change not mirrored."
  echo "[parity] Changed in range: ${RANGE}"
  echo "[parity] Rule: if one engine changes, verify/update other before push."
  echo "[parity] Required pair:"
  echo "  - ${PHP_ENGINE}"
  echo "  - ${GO_ENGINE}"
  exit 1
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
