<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0176: Parses the JSON response from CpuAiClient into structured decisions.
 */
final class CpuAiDecisionParser
{
    private const VALID_TYPES = [
        'formation', 'training', 'transfer_buy', 'transfer_sell',
        'auction_bid', 'staff_fire', 'staff_hire_role', 'sponsor_bid',
        'captain_set', 'contract_renew', 'contract_terminate',
    ];

    /**
     * Decode the JSON envelope the model is asked to return (a "decisions" array plus a
     * summary string). Null means the content did not even have that shape: empty,
     * truncated mid-JSON, not an object, or missing/malformed "decisions" key -- a real
     * parse failure. An object with an empty "decisions" array still decodes fine here:
     * the model deliberately found nothing to do, which is not a parse failure.
     *
     * @return array{decisions: array<int, mixed>, summary?: string}|null
     */
    private static function decodeEnvelope(string $content): ?array
    {
        if ($content === '') {
            return null;
        }

        // Strip markdown code block if present
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $content, $m)) {
            $content = $m[1];
        }

        $decoded = json_decode(trim($content), true);
        if (!is_array($decoded) || !isset($decoded['decisions']) || !is_array($decoded['decisions'])) {
            return null;
        }

        return $decoded;
    }

    /**
     * True when the model returned a well-formed envelope with a deliberately empty
     * decisions array -- a valid nothing-to-do-this-week answer, not a parse failure.
     * Production logs (2026-12-21, first CPU AI run on the shared Ollama VPS) showed this is
     * the actual shape of most parse_empty cases, not truncation.
     */
    public static function isEmptyByDesign(string $content): bool
    {
        $decoded = self::decodeEnvelope($content);
        return $decoded !== null && $decoded['decisions'] === [];
    }

    /**
     * Parse raw LLM content string into array of validated decision arrays.
     * Returns empty array both on a real parse failure and on a well-formed empty
     * decisions answer -- callers that need to tell those apart use isEmptyByDesign().
     *
     * @return array<int, array{type:string, payload:array<string,mixed>, rationale:string}>
     */
    public static function parse(string $content): array
    {
        $decoded = self::decodeEnvelope($content);
        if ($decoded === null) {
            return [];
        }

        $result = [];
        foreach (array_slice($decoded['decisions'], 0, 3) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $type    = (string) ($d['type'] ?? '');
            $payload = $d['payload'] ?? [];
            if (!in_array($type, self::VALID_TYPES, true) || !is_array($payload)) {
                continue;
            }
            $result[] = [
                'type'      => $type,
                'payload'   => $payload,
                'rationale' => mb_substr((string) ($d['rationale'] ?? ''), 0, 500),
            ];
        }

        return $result;
    }
}
