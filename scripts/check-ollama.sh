#!/usr/bin/env bash
set -euo pipefail

# Gold Manager — Ollama health check & auto-install models
# Usage: bash scripts/check-ollama.sh
# Run from the gold-manager root directory (where docker-compose.yml lives)

CONTAINER="gold-manager-v2-ollama"
PHP_CONTAINER="gold-manager-v2-php"

ANALYSIS_MODEL="gemma4:e2b-it-qat"

# Models required by Gold Manager
REQUIRED_MODELS=(
    "$ANALYSIS_MODEL"   # OpponentAnalysisService (tactical analysis)
    "telecronista"      # CommentaryTemplateService (match commentary IT)
    "qwen2:1.5b"        # ScoutingAiService + name generation
)

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m'

ok()   { echo -e "  ${GREEN}✓${NC} $1"; }
fail() { echo -e "  ${RED}✗${NC} $1"; }
warn() { echo -e "  ${YELLOW}⚠${NC} $1"; }

echo "══════════════════════════════════════════════════"
echo " Gold Manager — Ollama Health Check"
echo "══════════════════════════════════════════════════"
echo ""

# 1. Container running?
echo "1) Container status"
if docker ps --format '{{.Names}}' | grep -q "^${CONTAINER}$"; then
    ok "Container ${CONTAINER} is running"
else
    fail "Container ${CONTAINER} is NOT running"
    echo "   Fix: docker compose up -d ollama"
    exit 1
fi

# 2. List installed models
echo ""
echo "2) Installed models"
INSTALLED=$(docker exec "$CONTAINER" ollama list 2>/dev/null || echo "")
if [ -z "$INSTALLED" ]; then
    fail "Cannot list models (ollama not responding)"
    exit 1
fi
echo "$INSTALLED"

# 3. Check & install missing models
echo ""
echo "3) Required models check"
MISSING=0
for model in "${REQUIRED_MODELS[@]}"; do
    # Prefix match: an untagged name also matches its :latest entry
    if echo "$INSTALLED" | grep -qi "^${model}"; then
        ok "${model} — installed"
    else
        warn "${model} — MISSING, pulling..."
        docker exec "$CONTAINER" ollama pull "$model" && ok "${model} — installed" || fail "${model} — pull failed"
        MISSING=$((MISSING + 1))
    fi
done

# 4. Test connectivity from PHP container
echo ""
echo "4) Connectivity test (PHP → Ollama)"
RESPONSE=$(docker exec "$PHP_CONTAINER" curl -s --max-time 10 http://ollama:11434/api/tags 2>&1 || echo "FAIL")
if echo "$RESPONSE" | grep -q '"models"'; then
    ok "PHP container can reach Ollama"
else
    fail "PHP container CANNOT reach Ollama"
    echo "   Response: ${RESPONSE:0:200}"
fi

# 5. Quick model test
echo ""
echo "5) Model response test (${ANALYSIS_MODEL})"
TEST_RESPONSE=$(docker exec "$PHP_CONTAINER" curl -s --max-time 60 \
    http://ollama:11434/api/generate \
    -d "{\"model\":\"${ANALYSIS_MODEL}\",\"prompt\":\"Say OK\",\"stream\":false,\"think\":false,\"options\":{\"num_predict\":5}}" 2>&1 || echo "TIMEOUT")
if echo "$TEST_RESPONSE" | grep -q '"done":true'; then
    RESP_TEXT=$(echo "$TEST_RESPONSE" | grep -o '"response":"[^"]*"' | head -1)
    ok "${ANALYSIS_MODEL} responds: ${RESP_TEXT}"
else
    fail "${ANALYSIS_MODEL} did not respond in time"
    echo "   Response: ${TEST_RESPONSE:0:200}"
    echo ""
    echo "   This may be a cold-start issue. First call loads the model into RAM."
    echo "   Try running this script again — second call should be faster."
fi

# 6. .env check
echo ""
echo "6) .env configuration"
if [ -f .env ]; then
    LLM_ENABLED=$(grep -E '^GM_LLM_ENABLED=' .env | cut -d= -f2 | tr -d ' ')
    LLM_MODEL=$(grep -E '^GM_LLM_MODEL=' .env | cut -d= -f2 | tr -d ' ')
    [ "$LLM_ENABLED" = "1" ] && ok "GM_LLM_ENABLED=1" || warn "GM_LLM_ENABLED=${LLM_ENABLED:-not set}"
    [ -n "$LLM_MODEL" ] && ok "GM_LLM_MODEL=${LLM_MODEL}" || warn "GM_LLM_MODEL not set (default: telecronista)"
else
    warn ".env file not found"
fi

# 7. Disk usage
echo ""
echo "7) Ollama disk usage"
DISK=$(docker exec "$CONTAINER" du -sh /root/.ollama/models 2>/dev/null || echo "? unknown")
echo "   Models: ${DISK}"

echo ""
echo "══════════════════════════════════════════════════"
echo " Done. All checks complete."
echo "══════════════════════════════════════════════════"
