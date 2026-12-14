package engine

import (
	"os"
	"strconv"
	"strings"
	"time"
)

func llmProvider() string {
	return envString("GM_LLM_PROVIDER", "ollama")
}

func llmEndpoint() string {
	return envString("GM_LLM_ENDPOINT", "http://ollama:11434/api/generate")
}

func llmModel() string {
	return envString("GM_LLM_MODEL", "telecronista")
}

func llmTimeoutMs(defaultMs int) time.Duration {
	return time.Duration(envInt("GM_LLM_TIMEOUT_MS", defaultMs)) * time.Millisecond
}

func envString(key, fallback string) string {
	value := strings.TrimSpace(os.Getenv(key))
	if value == "" {
		return fallback
	}
	return value
}

func envInt(key string, fallback int) int {
	raw := strings.TrimSpace(os.Getenv(key))
	if raw == "" {
		return fallback
	}
	value, err := strconv.Atoi(raw)
	if err != nil || value <= 0 {
		return fallback
	}
	return value
}
