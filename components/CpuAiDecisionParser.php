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
     * Parse raw LLM content string into array of validated decision arrays.
     * Returns empty array on any parse failure.
     *
     * @return array<int, array{type:string, payload:array<string,mixed>, rationale:string}>
     */
    public static function parse(string $content): array
    {
        if ($content === '') {
            return [];
        }

        // Strip markdown code block if present
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $content, $m)) {
            $content = $m[1];
        }

        $decoded = json_decode(trim($content), true);
        if (!is_array($decoded) || !isset($decoded['decisions']) || !is_array($decoded['decisions'])) {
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
