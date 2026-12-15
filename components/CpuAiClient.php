<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0176: Calls a local LLM via Ollama /api/chat for CPU AI Manager decisions.
 *
 * Uses env vars:
 *   GM_AI_MANAGER_ENABLED   explicit opt-in (default: disabled)
 *   GM_AI_MANAGER_ENDPOINT  (default: http://ollama:11434/api/chat)
 *   GM_AI_MANAGER_MODEL     (default: qwen2:1.5b, small enough for the VPS)
 *   GM_AI_MANAGER_TIMEOUT   timeout in ms (default: 45000)
 */
final class CpuAiClient implements CpuAiClientInterface
{
    /** Disabled unless explicitly enabled; deterministic CPU autonomy keeps running. */
    public static function isEnabled(): bool
    {
        $v = strtolower(trim((string) getenv('GM_AI_MANAGER_ENABLED')));
        if ($v === '') {
            return false;
        }
        return !in_array($v, ['0', 'false', 'no', 'off'], true);
    }

    /**
     * The small model sometimes repeats decisions without ever closing the list: uncapped, it held
     * the request until the timeout. Three decisions fit comfortably; a cut answer is retried.
     */
    private const NUM_PREDICT = 500;

    // SIP-0176/0225 audit (2026-09-16): production logs of the small local model (qwen2:1.5b)
    // showed two recurring mistakes this prompt now targets directly: (1) wrong payload key names
    // for "formation" and "contract_renew"/"contract_terminate" (guessed "formation"/"id" instead
    // of the documented key) — those are also tolerated on the apply side as a safety net, see
    // resolveAiFormationModule()/resolveAiPlayerId(); (2) staff roles confused with player
    // positions (e.g. "GK") and repeated attempts to fire the head coach, which is always rejected
    // (head-coach replacement is deterministic/auction-backed, not AI-controlled).
    private const SYSTEM_PROMPT = <<<PROMPT
You are an AI football manager making decisions for a CPU-controlled club.
Given the team state as JSON, return a JSON object with a "decisions" array (max 3 items) and a "summary" string.
Each decision must have: "type" (string), "payload" (object), "rationale" (string, max 100 chars).
Valid types: formation, training, transfer_buy, transfer_sell, auction_bid, staff_fire, staff_hire_role, sponsor_bid, captain_set, contract_renew, contract_terminate.
Payload keys per type:
- formation: {"module": "4-3-3"} (module is one of the modules listed in the team context)
- contract_renew / contract_terminate: {"player_id": 123}
- staff_fire / staff_hire_role: {"role": "..."} — role must be one of: assistant_coach, goalkeeping_coach, fitness_coach, doctor, scout, match_analyst, youth_coach. NEVER "head_coach" (protected, cannot be fired via AI) and NEVER a player position like GK/DF/MF/FW.
Budget rule: never bid more than 25% of available budget in a single action.
Priority: critical roster gaps > budget rescue > form/fitness > tactical optimization.
Return ONLY valid JSON. No markdown, no explanation outside JSON.
PROMPT;

    public static function endpoint(): string
    {
        $v = trim((string) getenv('GM_AI_MANAGER_ENDPOINT'));
        return $v !== '' ? $v : 'http://ollama:11434/api/chat';
    }

    public static function model(): string
    {
        $v = trim((string) getenv('GM_AI_MANAGER_MODEL'));
        return $v !== '' ? $v : 'qwen2:1.5b';
    }

    public static function timeoutMs(): int
    {
        $v = trim((string) getenv('GM_AI_MANAGER_TIMEOUT'));
        return ctype_digit($v) ? max(10000, min(120000, (int) $v)) : 45000;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function request(array $context): array
    {
        return [
            'model'  => self::model(),
            'stream' => false,
            'format' => 'json',
            'options' => ['temperature' => 0.3, 'top_p' => 0.8, 'num_predict' => self::NUM_PREDICT],
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user',   'content' => json_encode($context, JSON_UNESCAPED_UNICODE)],
            ],
        ];
    }

    /**
     * Send a team context array to the LLM and return the raw content string.
     * Returns empty string on any error (silent failure).
     */
    public function chat(array $context): string
    {
        $payload = json_encode(self::request($context));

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
            return '';
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return '';
        }

        // Ollama /api/chat response: { "message": { "role": "assistant", "content": "..." } }
        return (string) ($decoded['message']['content'] ?? '');
    }
}
