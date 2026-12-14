#!/bin/bash
set -e

# Start ollama serve in background
ollama serve &
SERVE_PID=$!

# Wait for ollama to be ready
echo "[ollama-init] Waiting for Ollama to start..."
for i in $(seq 1 30); do
    if ollama list >/dev/null 2>&1; then
        echo "[ollama-init] Ollama is ready."
        break
    fi
    sleep 1
done

# Detect available RAM
TOTAL_RAM_KB=$(grep MemTotal /proc/meminfo | awk '{print $2}')
AVAIL_MB=$((TOTAL_RAM_KB / 1024))
echo "[ollama-init] Available RAM: ${AVAIL_MB} MB"

# Select analysis model based on RAM.
# 2026-12-09: gemma3:4b on CPU with the ~2900-token analysis prompt measured 5.7-5.8GB
# RSS in production, enough to trigger the host OOM killer on an 8GB box alongside
# DB/redis/PHP/worker-go. The old >=5000 threshold left no safety margin; raised to
# >=10000 so only hosts with real headroom above the rest of the stack pick it.
if [ "$AVAIL_MB" -ge 16000 ]; then
    ANALYSIS_MODEL="gemma4"
elif [ "$AVAIL_MB" -ge 12000 ]; then
    ANALYSIS_MODEL="gemma3:12b"
elif [ "$AVAIL_MB" -ge 10000 ]; then
    ANALYSIS_MODEL="gemma3:4b"
else
    ANALYSIS_MODEL="qwen2:1.5b"
fi
echo "[ollama-init] Analysis model: ${ANALYSIS_MODEL}"

# Pull base models
for model in "qwen2:1.5b" "$ANALYSIS_MODEL"; do
    base="${model%%:*}"
    if ollama list 2>/dev/null | grep -qi "^${base}"; then
        echo "[ollama-init] ${model} already installed"
    else
        echo "[ollama-init] Pulling ${model}..."
        ollama pull "$model" || echo "[ollama-init] WARN: failed to pull ${model}"
    fi
done

# Create custom models from Modelfiles
for mf in /modelfiles/Modelfile.*; do
    [ -f "$mf" ] || continue
    name="${mf##*/Modelfile.}"
    if ollama list 2>/dev/null | grep -qi "^${name}"; then
        echo "[ollama-init] ${name} already exists"
    else
        echo "[ollama-init] Creating ${name}..."
        ollama create "$name" -f "$mf" || echo "[ollama-init] WARN: failed to create ${name}"
    fi
done

echo "[ollama-init] Setup complete. Models ready."

# Wait for ollama serve
wait $SERVE_PID
