<?php

declare(strict_types=1);

namespace app\components;

use Yii;

final class AiScoutingValidator
{
    /**
     * Validates an AI scouting response against the expected schema.
     *
     * @param array $response Raw parsed AI response
     * @return array{valid:bool, errors:string[], sanitized:array}
     */
    public static function validate(array $response): array
    {
        $errors = [];

        if (!isset($response['summary']) || !is_string($response['summary'])) {
            $errors[] = 'Missing or invalid summary';
        }

        $ranked = $response['ranked'] ?? null;
        if (!is_array($ranked)) {
            $errors[] = 'Missing or invalid ranked array';
            return self::result(false, $errors, $response);
        }

        foreach ($ranked as $i => $item) {
            if (!is_array($item)) {
                $errors[] = "ranked[$i] is not an array";
                continue;
            }
            if (empty($item['player_id'])) {
                $errors[] = "ranked[$i] missing player_id";
            }
            if (isset($item['ai_score'])) {
                $score = (int) $item['ai_score'];
                if ($score < 0 || $score > 100) {
                    $errors[] = "ranked[$i] ai_score out of range: $score";
                }
            }
        }

        $summary = trim((string) ($response['summary'] ?? ''));
        if (strlen($summary) > 0 && strlen($summary) < 5) {
            $errors[] = 'Summary too short (min 5 chars)';
        }

        if (!empty($errors)) {
            Yii::warning('AI scouting validation failed: ' . implode('; ', $errors), __METHOD__);
            return self::result(false, $errors, $response);
        }

        return self::result(true, [], self::sanitize($response));
    }

    /**
     * @return array{valid:bool, errors:string[], sanitized:array}
     */
    private static function result(bool $valid, array $errors, array $data): array
    {
        return ['valid' => $valid, 'errors' => $errors, 'sanitized' => $data];
    }

    private static function sanitize(array $response): array
    {
        $ranked = [];
        foreach ((array) ($response['ranked'] ?? []) as $item) {
            if (!is_array($item) || empty($item['player_id'])) {
                continue;
            }
            $ranked[] = [
                'player_id' => (int) $item['player_id'],
                'ai_rank' => max(1, (int) ($item['ai_rank'] ?? 999)),
                'ai_score' => max(0, min(100, (int) ($item['ai_score'] ?? 0))),
                'ai_reason' => mb_substr(trim((string) ($item['ai_reason'] ?? '')), 0, 255),
                'pros' => array_values(array_filter(array_map('strval', (array) ($item['pros'] ?? [])))),
                'cons' => array_values(array_filter(array_map('strval', (array) ($item['cons'] ?? [])))),
            ];
        }

        return [
            'summary' => mb_substr(trim((string) ($response['summary'] ?? '')), 0, 500),
            'ranked' => $ranked,
        ];
    }
}
