<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0207 Level 3 — dedicated "moderatore" LLM, separate from the match-commentary model.
 *
 * It is the SECOND gate: invoked only after Level 1 (length/format) and Level 2 (blocklist)
 * pass, to catch contextual offenses the blocklist misses (masked hate, allusions).
 * Its config, endpoint, model and budget are independent from the commentary/CPU models.
 *
 * Env vars (all optional; the whole gate is opt-in and OFF by default):
 *   GM_MODERATOR_ENABLED           explicit opt-in (default: disabled)
 *   GM_MODERATOR_ENDPOINT          (default: http://ollama:11434/api/chat)
 *   GM_MODERATOR_MODEL             (default: qwen2:1.5b — separate from the telecronista model)
 *   GM_MODERATOR_TIMEOUT           timeout in ms (default: 8000 — this is a synchronous gate)
 *   GM_MODERATOR_FIELDS            csv of fields where L3 runs (default: chat)
 *   GM_MODERATOR_BLOCK_THRESHOLD   confidence ≥ this + status=blocked → block  (default: 0.85)
 *   GM_MODERATOR_REVIEW_THRESHOLD  confidence ≥ this → review                    (default: 0.50)
 *   GM_MODERATOR_FALLBACK          on error: "hold" or "allow" (default per field: chat holds,
 *                                  persisted names allow+flag)
 */
final class ModeratorClient implements ModeratorClientInterface
{
    private const SYSTEM_PROMPT = <<<PROMPT
You are a strict but fair content moderator for a football-manager game.
You receive a JSON object: {"text": "...", "field": "team_name|stadium_name|chat", "lang": "it|en"}.
Judge ONLY the text. Return a JSON object with exactly these keys:
  "status": one of "allowed", "review", "blocked"
  "category": one of "offensive", "hate", "sexual", "spam", "impersonation", "none"
  "confidence": a number between 0 and 1
"blocked" = clear slur, hate speech, sexual or harassing content.
"review" = borderline or ambiguous, a human should look.
"allowed" = clean.
Return ONLY valid JSON. No markdown, no text outside the JSON.
PROMPT;

    public static function isEnabled(): bool
    {
        $v = strtolower(trim((string) getenv('GM_MODERATOR_ENABLED')));
        if ($v === '') {
            return false;
        }

        return !in_array($v, ['0', 'false', 'no', 'off'], true);
    }

    public static function enabledForField(string $field): bool
    {
        $raw = trim((string) getenv('GM_MODERATOR_FIELDS'));
        $fields = $raw !== '' ? array_map('trim', explode(',', strtolower($raw))) : ['chat'];

        return in_array(strtolower($field), $fields, true);
    }

    public static function endpoint(): string
    {
        $v = trim((string) getenv('GM_MODERATOR_ENDPOINT'));

        return $v !== '' ? $v : 'http://ollama:11434/api/chat';
    }

    public static function model(): string
    {
        $v = trim((string) getenv('GM_MODERATOR_MODEL'));

        return $v !== '' ? $v : 'qwen2:1.5b';
    }

    public static function timeoutMs(): int
    {
        $v = trim((string) getenv('GM_MODERATOR_TIMEOUT'));

        return ctype_digit($v) ? max(2000, min(30000, (int) $v)) : 8000;
    }

    public static function blockThreshold(): float
    {
        return self::floatEnv('GM_MODERATOR_BLOCK_THRESHOLD', 0.85);
    }

    public static function reviewThreshold(): float
    {
        // 0.60, not 0.50: small models emit review/0.5 as an "unsure" default for benign
        // text, so 0.5 would flag clean chat. Confident reviews (≥0.6) and blocks still fire.
        return self::floatEnv('GM_MODERATOR_REVIEW_THRESHOLD', 0.60);
    }

    /**
     * Whether a failed/unreachable model should HOLD the content (reject) or ALLOW+flag it.
     * Default: chat holds (public, transient); persisted names allow+flag (private, reviewable).
     * Overridable globally with GM_MODERATOR_FALLBACK=hold|allow.
     */
    public static function fallbackHolds(string $field): bool
    {
        $policy = strtolower(trim((string) getenv('GM_MODERATOR_FALLBACK')));
        if ($policy === 'hold') {
            return true;
        }
        if ($policy === 'allow') {
            return false;
        }

        return strtolower($field) === ContentModerationService::FIELD_CHAT;
    }

    public function moderate(string $text, string $field, string $lang): array
    {
        $payload = json_encode([
            'model'   => self::model(),
            'stream'  => false,
            'format'  => 'json',
            'options' => ['temperature' => 0.0, 'top_p' => 0.8],
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user',   'content' => json_encode(
                    ['text' => $text, 'field' => $field, 'lang' => $lang],
                    JSON_UNESCAPED_UNICODE
                )],
            ],
        ]);

        $handle = curl_init(self::endpoint());
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT_MS     => self::timeoutMs(),
            CURLOPT_RETURNTRANSFER => true,
        ]);

        $raw = curl_exec($handle);
        $err = curl_error($handle);
        unset($handle);

        if ($err || !is_string($raw) || $raw === '') {
            throw new \RuntimeException('moderator unreachable: ' . ($err ?: 'empty response'));
        }

        $decoded = json_decode($raw, true);
        $content = is_array($decoded) ? (string) ($decoded['message']['content'] ?? '') : '';
        $verdict = json_decode($content, true);
        if (!is_array($verdict) || !isset($verdict['status'])) {
            throw new \RuntimeException('moderator returned unparseable verdict');
        }

        return [
            'status'     => strtolower((string) $verdict['status']),
            'category'   => strtolower((string) ($verdict['category'] ?? 'none')),
            'confidence' => (float) ($verdict['confidence'] ?? 0.0),
        ];
    }

    private static function floatEnv(string $key, float $default): float
    {
        $raw = trim((string) getenv($key));
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }

        return max(0.0, min(1.0, (float) $raw));
    }
}
