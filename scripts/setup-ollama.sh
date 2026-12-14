#!/usr/bin/env bash
set -euo pipefail

# Gold Manager — Ollama auto-setup
# Detects available RAM, pulls appropriate models, creates custom models,
# and updates .env configuration.
#
# Usage: bash scripts/setup-ollama.sh

CONTAINER="gold-manager-v2-ollama"
PHP_CONTAINER="gold-manager-v2-php"
MODELFILE_DIR=".docker/ollama"
ENV_FILE=".env"

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
NC='\033[0m'

ok()   { echo -e "  ${GREEN}✓${NC} $1"; }
fail() { echo -e "  ${RED}✗${NC} $1"; }
warn() { echo -e "  ${YELLOW}⚠${NC} $1"; }
info() { echo -e "  ${CYAN}→${NC} $1"; }

echo "══════════════════════════════════════════════════"
echo " Gold Manager — Ollama Auto-Setup"
echo "══════════════════════════════════════════════════"
echo ""

# ── 1) Check container ────────────────────────────────────────────────
echo "1) Checking Ollama container..."
if ! docker ps --format '{{.Names}}' | grep -q "^${CONTAINER}$"; then
    fail "Container ${CONTAINER} not running. Start it first: docker compose up -d ollama"
    exit 1
fi
ok "Container running"

# ── 2) Detect available RAM ───────────────────────────────────────────
echo ""
echo "2) Detecting available memory..."
TOTAL_RAM_KB=$(grep MemTotal /proc/meminfo | awk '{print $2}')
AVAIL_RAM_KB=$(grep MemAvailable /proc/meminfo | awk '{print $2}')
TOTAL_RAM_GB=$(echo "scale=1; $TOTAL_RAM_KB / 1048576" | bc)
AVAIL_RAM_GB=$(echo "scale=1; $AVAIL_RAM_KB / 1048576" | bc)
AVAIL_RAM_MB=$((AVAIL_RAM_KB / 1024))

info "Total: ${TOTAL_RAM_GB} GB | Available: ${AVAIL_RAM_GB} GB"

# ── 3) Choose analysis model based on RAM ─────────────────────────────
echo ""
echo "3) Selecting analysis model for available RAM..."

# Model RAM requirements (approximate):
#   gemma4       ~9.8 GB  (best quality)
#   gemma3:12b   ~7.5 GB
#   gemma3:4b    ~2.9 GB  (good balance)
#   qwen2:7b     ~4.7 GB
#   qwen2:1.5b   ~0.9 GB  (fallback)

if [ "$AVAIL_RAM_MB" -ge 12000 ]; then
    ANALYSIS_MODEL="gemma4"
    info "RAM >= 12 GB → using gemma4 (best quality)"
elif [ "$AVAIL_RAM_MB" -ge 8000 ]; then
    ANALYSIS_MODEL="gemma3:12b"
    info "RAM >= 8 GB → using gemma3:12b"
elif [ "$AVAIL_RAM_MB" -ge 4000 ]; then
    ANALYSIS_MODEL="gemma3:4b"
    info "RAM >= 4 GB → using gemma3:4b (recommended)"
elif [ "$AVAIL_RAM_MB" -ge 2000 ]; then
    ANALYSIS_MODEL="qwen2:1.5b"
    info "RAM >= 2 GB → using qwen2:1.5b (lightweight)"
else
    ANALYSIS_MODEL="qwen2:1.5b"
    warn "RAM < 2 GB → using qwen2:1.5b (minimum)"
fi

echo ""
echo "   Selected models:"
echo "   ├── Analysis:    ${ANALYSIS_MODEL}"
echo "   ├── Commentary:  telecronista (custom, from qwen2:1.5b)"
echo "   ├── Scouting:    qwen2:1.5b"
echo "   └── Names:       qwen2:1.5b"

# ── 4) Pull base models ──────────────────────────────────────────────
echo ""
echo "4) Pulling base models..."

MODELS_TO_PULL=("qwen2:1.5b")
if [ "$ANALYSIS_MODEL" != "qwen2:1.5b" ]; then
    MODELS_TO_PULL+=("$ANALYSIS_MODEL")
fi

for model in "${MODELS_TO_PULL[@]}"; do
    INSTALLED=$(docker exec "$CONTAINER" ollama list 2>/dev/null || echo "")
    base="${model%%:*}"
    if echo "$INSTALLED" | grep -qi "^${base}"; then
        ok "${model} — already installed"
    else
        info "${model} — pulling..."
        if docker exec "$CONTAINER" ollama pull "$model" 2>&1 | tail -1; then
            ok "${model} — installed"
        else
            fail "${model} — pull failed"
        fi
    fi
done

# ── 5) Create custom models ──────────────────────────────────────────
echo ""
echo "5) Creating custom models..."

for modelfile in "$MODELFILE_DIR"/Modelfile.*; do
    [ -f "$modelfile" ] || continue
    name="${modelfile##*/Modelfile.}"

    INSTALLED=$(docker exec "$CONTAINER" ollama list 2>/dev/null || echo "")
    if echo "$INSTALLED" | grep -qi "^${name}"; then
        ok "${name} — already exists"
        continue
    fi

    info "${name} — creating from ${modelfile}..."
    docker cp "$modelfile" "${CONTAINER}:/tmp/Modelfile.${name}"
    if docker exec "$CONTAINER" ollama create "$name" -f "/tmp/Modelfile.${name}" 2>&1 | tail -1; then
        ok "${name} — created"
    else
        fail "${name} — creation failed"
    fi
done

# ── 6) Update .env ───────────────────────────────────────────────────
echo ""
echo "6) Updating .env configuration..."

if [ -f "$ENV_FILE" ]; then
    for KEY in GM_LLM_MODEL GM_LLM_ANALYSIS_MODEL; do
        if grep -q "^${KEY}=" "$ENV_FILE"; then
            sed -i "s|^${KEY}=.*|${KEY}=${ANALYSIS_MODEL}|" "$ENV_FILE"
        fi
    done
    if ! grep -q "^GM_LLM_MODEL=" "$ENV_FILE"; then
        echo "GM_LLM_MODEL=${ANALYSIS_MODEL}" >> "$ENV_FILE"
    fi
    ok "GM_LLM_MODEL=${ANALYSIS_MODEL}"
else
    warn ".env not found — skipping config update"
fi

# ── 7) Connectivity test ─────────────────────────────────────────────
echo ""
echo "7) Testing connectivity..."

RESPONSE=$(docker exec "$PHP_CONTAINER" curl -s --max-time 5 http://ollama:11434/api/tags 2>&1 || echo "FAIL")
if echo "$RESPONSE" | grep -q '"models"'; then
    ok "PHP → Ollama connectivity OK"
else
    fail "PHP cannot reach Ollama"
fi

# ── 8) Quick model test ──────────────────────────────────────────────
echo ""
echo "8) Testing ${ANALYSIS_MODEL} response..."

TEST=$(docker exec "$PHP_CONTAINER" curl -s --max-time 60 \
    http://ollama:11434/api/generate \
    -d "{\"model\":\"${ANALYSIS_MODEL}\",\"prompt\":\"Say OK\",\"stream\":false,\"options\":{\"num_predict\":5}}" \
    2>&1 || echo "TIMEOUT")

if echo "$TEST" | grep -q '"done":true'; then
    ok "${ANALYSIS_MODEL} responds correctly"
else
    ERR=$(echo "$TEST" | grep -o '"error":"[^"]*"' || echo "$TEST")
    fail "${ANALYSIS_MODEL} test failed: ${ERR:0:100}"
fi

# ── Summary ──────────────────────────────────────────────────────────
echo ""
echo "══════════════════════════════════════════════════"
echo " Setup complete!"
echo ""
echo " Analysis model: ${ANALYSIS_MODEL}"
echo " Commentary:     telecronista"
echo " RAM available:  ${AVAIL_RAM_GB} GB"
echo ""
echo " Restart PHP to pick up .env changes:"
echo "   docker compose restart php"
echo "══════════════════════════════════════════════════"
