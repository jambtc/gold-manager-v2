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
     * Endpoint for analysis calls. A report keeps the CPU busy for minutes, so it can be served
     * by a separate low-priority Ollama; by default it shares the commentary endpoint.
     */
    public static function analysisEndpoint(): string
    {
        return self::envString('GM_LLM_ANALYSIS_ENDPOINT', self::endpoint());
    }

    /**
     * Request body shared by the analysis calls (JSON answer, no streaming).
     *
     * `think` is off because a reasoning model spends the `num_predict` budget on its hidden
     * reasoning and returns a truncated, unparsable report. Other models ignore the flag.
     *
     * @param array<string, int|float> $options
     * @return array<string, mixed>
     */
    public static function analysisRequest(string $prompt, array $options): array
    {
        return [
            'model' => self::analysisModel(),
            'prompt' => $prompt,
            'stream' => false,
            'format' => 'json',
            'think' => false,
            'options' => $options,
        ];
    }

    /**
     * Timeout in ms for analysis calls — they need far more time than the commentary model.
     *
     * On CPU a full opponent report needs minutes, not seconds. The old 600s ceiling silently capped what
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
