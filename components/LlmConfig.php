<?php

declare(strict_types=1);

namespace app\components;

final class LlmConfig
{
    public static function provider(): string
    {
        return self::envString('GM_LLM_PROVIDER', 'ollama');
    }

    public static function endpoint(): string
    {
        return self::envString('GM_LLM_ENDPOINT', 'http://ollama:11434/api/generate');
    }

    public static function model(): string
    {
        return self::envString('GM_LLM_MODEL', 'telecronista');
    }

    /** Returns the commentary model for the given BCP-47 language tag. */
    public static function commentaryModel(string $lang = 'it-IT'): string
    {
        $map = [
            'en-US' => self::envString('GM_LLM_MODEL_EN', 'telecronista-en'),
        ];
        $base = str_starts_with($lang, 'it') ? self::model() : ($map[$lang] ?? self::model());
        return $base;
    }

    public static function nameModel(): string
    {
        return self::envString('GM_LLM_NAME_MODEL', 'qwen2:1.5b');
    }

    /** Model used for tactical analysis (opponent analysis). Needs to be a capable chat model. */
    public static function analysisModel(): string
    {
        $explicit = self::envString('GM_LLM_ANALYSIS_MODEL', '');
        return $explicit !== '' ? $explicit : self::model();
    }

    /**
     * Timeout in ms for analysis calls — gemma4 needs far more time than the commentary model.
     *
     * On CPU it reads a ~2900-token prompt at ~17 tok/s and writes at ~4.4 tok/s, so a full
     * opponent report needs minutes, not seconds. The old 600s ceiling silently capped what
     * `.env` could ask for; the ceiling is now 4h, which is a limit against a HUNG Ollama
     * rather than a slow one. Whatever is set here, `OpponentAnalysisJob::getTtr()` keeps the
     * queue reservation longer, or a second worker would start the same job over.
     */
    public static function analysisTimeoutMs(): int
    {
        $raw = trim((string) getenv('GM_LLM_ANALYSIS_TIMEOUT_MS'));
        $value = ctype_digit($raw) ? (int) $raw : 300000;
        return max(10000, min(14400000, $value));
    }

    public static function timeoutMs(): int
    {
        $raw = trim((string) getenv('GM_LLM_TIMEOUT_MS'));
        $value = ctype_digit($raw) ? (int) $raw : 30000;
        return max(5000, min(120000, $value));
    }

    private static function envString(string $key, string $fallback): string
    {
        $value = trim((string) getenv($key));
        return $value !== '' ? $value : $fallback;
    }
}
