#!/usr/bin/env bash
# Inizializza i modelli Ollama necessari per gold-manager.
# Sicuro da eseguire più volte: salta i modelli già presenti.
# Uso: ./scripts/init-ollama.sh [<container>]
#   <container>  Nome del container Ollama (default: gold-manager-v2-ollama)

set -euo pipefail

CONTAINER="${1:-gold-manager-v2-ollama}"
MODELFILE_DIR="$(cd "$(dirname "$0")/../.docker/ollama" && pwd)"

# Modelli da scaricare dal registry Ollama
PULL_MODELS=(
  "qwen2:1.5b"
  "gemma4:e2b-it-qat"
)

# Modelli custom da creare con Modelfile locale
# Formato: "nome:tag|percorso_modelfile"
CUSTOM_MODELS=(
  "telecronista:latest|${MODELFILE_DIR}/Modelfile.telecronista"
  "telecronista-en:latest|${MODELFILE_DIR}/Modelfile.telecronista-en"
  # SIP-0207 Level 3: dedicated UGC moderation model (JSON verdict, FROM qwen2:1.5b).
  "moderatore:latest|${MODELFILE_DIR}/Modelfile.moderatore"
)

echo "==> Attendo che Ollama sia pronto nel container '${CONTAINER}'..."
for i in $(seq 1 30); do
  if docker exec "${CONTAINER}" ollama list >/dev/null 2>&1; then
    break
  fi
  if [ "$i" -eq 30 ]; then
    echo "ERRORE: Ollama non risponde dopo 30 tentativi."
    exit 1
  fi
  echo "   tentativo ${i}/30..."
  sleep 2
done

# Recupera lista modelli già installati
INSTALLED=$(docker exec "${CONTAINER}" ollama list 2>/dev/null | awk 'NR>1 {print $1}')

pull_if_missing() {
  local model="$1"
  if echo "${INSTALLED}" | grep -qF "${model}"; then
    echo "  [skip] ${model} già presente"
  else
    echo "  [pull] ${model} ..."
    docker exec "${CONTAINER}" ollama pull "${model}"
    echo "  [ok]   ${model}"
  fi
}

create_if_missing() {
  local tag="$1"
  local modelfile="$2"
  if echo "${INSTALLED}" | grep -qF "${tag}"; then
    echo "  [skip] ${tag} già presente"
  else
    echo "  [build] ${tag} da ${modelfile} ..."
    # Copia il Modelfile dentro il container, poi crea il modello
    docker cp "${modelfile}" "${CONTAINER}:/tmp/Modelfile.tmp"
    docker exec "${CONTAINER}" ollama create "${tag}" -f /tmp/Modelfile.tmp
    docker exec "${CONTAINER}" rm -f /tmp/Modelfile.tmp
    echo "  [ok]   ${tag}"
  fi
}

echo ""
echo "==> Modelli standard"
for m in "${PULL_MODELS[@]}"; do
  pull_if_missing "${m}"
done

echo ""
echo "==> Modelli custom"
for entry in "${CUSTOM_MODELS[@]}"; do
  tag="${entry%%|*}"
  mfile="${entry##*|}"
  create_if_missing "${tag}" "${mfile}"
done

echo ""
echo "==> Modelli installati:"
docker exec "${CONTAINER}" ollama list

echo ""
echo "==> Init Ollama completato."
