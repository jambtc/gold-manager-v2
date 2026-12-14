<?php

declare(strict_types=1);

namespace app\components;

use Yii;

final class ScoutingAiService
{
    public static function enabled(): bool
    {
        $raw = getenv('GM_SCOUTING_AI_ENABLED');
        if ($raw !== false && trim((string) $raw) !== '') {
            return self::envBool('GM_SCOUTING_AI_ENABLED', CommentaryTemplateService::llmEnabled());
        }
        return CommentaryTemplateService::llmEnabled();
    }

    public static function endpoint(): string
    {
        $endpoint = trim((string) getenv('GM_SCOUTING_AI_ENDPOINT'));
        return $endpoint !== '' ? $endpoint : 'http://ollama:11434/api/generate';
    }

    public static function model(): string
    {
        $model = trim((string) getenv('GM_SCOUTING_AI_MODEL'));
        return $model !== '' ? $model : 'qwen2:1.5b';
    }

    public static function timeoutMs(): int
    {
        $raw = trim((string) getenv('GM_SCOUTING_AI_TIMEOUT_MS'));
        $value = ctype_digit($raw) ? (int) $raw : 45000;
        return max(5000, min(120000, $value));
    }

    /**
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $candidates
     * @return array{status:string, model:string, summary:string, ranked:array<int, array<string, mixed>>, raw?:string}
     */
    public static function rankProspects(array $context, array $candidates): array
    {
        $model = self::model();
        $desiredCount = max(1, min(count($candidates), (int) ($context['desired_candidates'] ?? 1)));
        if (!self::enabled()) {
            return [
                'status' => 'fallback',
                'model' => 'fallback',
                'summary' => Yii::t('app', 'Ranking compiled by our chief scout.'),
                'ranked' => array_slice(self::fallbackRanked($candidates), 0, $desiredCount),
            ];
        }

        $prompt = self::buildPrompt($context, $candidates);
        $raw = self::callModel($prompt);
        $parsed = self::parseJson($raw);
        if ($parsed === null) {
            Yii::warning('AI scouting: response not parseable as JSON', __METHOD__);
            return [
                'status' => 'fallback',
                'model' => $model,
                'summary' => Yii::t('app', 'Ranking compiled by our chief scout.'),
                'ranked' => array_slice(self::fallbackRanked($candidates), 0, $desiredCount),
                'raw' => $raw,
            ];
        }

        $validation = AiScoutingValidator::validate($parsed);
        if (!$validation['valid']) {
            Yii::warning('AI scouting validation failed: ' . implode('; ', $validation['errors']), __METHOD__);
        }

        $ranked = array_slice(self::normalizeRanked($parsed['ranked'] ?? [], $candidates), 0, $desiredCount);
        if (empty($ranked)) {
            $ranked = array_slice(self::fallbackRanked($candidates), 0, $desiredCount);
            $status = 'fallback';
            $summary = (string) ($parsed['summary'] ?? Yii::t('app', 'Ranking compiled by our chief scout.'));
        } else {
            $status = 'ranked';
            $summary = trim((string) ($parsed['summary'] ?? ''));
            if ($summary === '') {
                $summary = Yii::t('app', 'AI ranking completed.');
            }
        }

        return [
            'status' => $status,
            'model' => $model,
            'summary' => $summary,
            'ranked' => $ranked,
            'raw' => $raw,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $candidates
     */
    /**
     * @param array<string, mixed> $playerContext
     * @return array{status:string, model:string, analysis:string, strengths:string[], weaknesses:string[], growth_tips:string[], raw?:string}
     */
    public static function analyzeGrowth(array $playerContext, int $tier): array
    {
        $model = self::model();
        if (!self::enabled() || $tier <= 0) {
            return [
                'status' => 'fallback',
                'model' => 'fallback',
                'analysis' => Yii::t('app', 'Assessment by our scouting department.'),
                'strengths' => [],
                'weaknesses' => [],
                'growth_tips' => [],
            ];
        }

        $prompt = self::buildGrowthPrompt($playerContext, $tier);
        $raw = self::callModel($prompt);
        $parsed = self::parseJson($raw);
        if ($parsed === null) {
            return [
                'status' => 'fallback',
                'model' => $model,
                'analysis' => Yii::t('app', 'Assessment by our scouting department.'),
                'strengths' => [],
                'weaknesses' => [],
                'growth_tips' => [],
                'raw' => $raw,
            ];
        }

        return [
            'status' => 'analyzed',
            'model' => $model,
            'analysis' => trim((string) ($parsed['analysis'] ?? Yii::t('app', 'Growth analysis completed.'))),
            'strengths' => array_values(array_filter(array_map('strval', (array) ($parsed['strengths'] ?? [])))),
            'weaknesses' => array_values(array_filter(array_map('strval', (array) ($parsed['weaknesses'] ?? [])))),
            'growth_tips' => array_values(array_filter(array_map('strval', (array) ($parsed['growth_tips'] ?? [])))),
            'raw' => $raw,
        ];
    }

    /**
     * @param array<string, mixed> $playerContext
     */
    private static function buildGrowthPrompt(array $playerContext, int $tier): string
    {
        $json = json_encode($playerContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $tierInstructions = match ($tier) {
            1 => 'Provide a brief growth outlook based on age and overall skill.',
            2 => 'Analyze individual skills to identify which areas have most room for improvement. Suggest training focus.',
            3 => 'Deep analysis: consider character traits, talents, and how training should be allocated for maximum growth. Suggest specific tactical training.',
            default => 'Full analysis: compare with roster context, suggest optimal training plan, predict timeline for skill development, and recommend tactical role evolution.',
        };

        return <<<PROMPT
You are a football youth development analyst.
Return ONLY valid JSON. No markdown. No prose. No code fences.

Task:
- Analyze this player's growth potential
- {$tierInstructions}
- Keep analysis concise (2-3 sentences)
- strengths/weaknesses: max 3 items each, short phrases
- growth_tips: max 3 actionable training recommendations

Output schema:
{
  "analysis": "concise growth outlook",
  "strengths": ["...", "..."],
  "weaknesses": ["...", "..."],
  "growth_tips": ["...", "..."]
}

Player data:
{$json}
PROMPT;
    }

    private static function buildPrompt(array $context, array $candidates): string
    {
        $json = json_encode([
            'scope' => $context['scope'] ?? 'senior',
            'team' => $context['team'] ?? [],
            'scout_efficiency' => $context['scout_efficiency'] ?? 0,
            'requested_roles' => $context['requested_roles'] ?? [],
            'budget' => $context['budget'] ?? 0,
            'scout_tier' => $context['scout_tier'] ?? 1,
            'desired_candidates' => $context['desired_candidates'] ?? 1,
            'candidates' => $candidates,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $lang = (string) ($context['language'] ?? (Yii::$app->language ?? 'it-IT'));
        $lang = in_array($lang, ['it-IT', 'en-US'], true) ? $lang : (str_starts_with($lang, 'it') ? 'it-IT' : 'en-US');
        // summary/ai_reason/pros/cons are read by the manager: they must be in their
        // language, and the queue worker's default is not the user's preference.
        $langInstruction = Yii::t('app', 'Always respond in English.', [], $lang);

        $desired = max(1, (int) ($context['desired_candidates'] ?? 1));
        $tier = max(1, min(4, (int) ($context['scout_tier'] ?? 1)));
        $scopeInstruction = ($context['scope'] ?? 'senior') === 'youth'
            ? 'These are generated academy candidates: prioritize potential, growth_rate, age and development upside. They are not transfer-market players.'
            : 'These are senior transfer-market candidates: balance immediate ability, growth and affordability.';

        return <<<PROMPT
You are a football scouting analyst reporting to your manager.
{$langInstruction} All free text (summary, ai_reason, pros, cons) must be in that language.
Return ONLY valid JSON. No markdown. No prose. No code fences.

What the candidate numbers mean:
- natural_overall: current ability; general_skill: current baseline;
- potential_gap: room left to grow — the single best growth signal;
- readiness: average of form, freshness and condition right now;
- score/confidence: our scouts' own rating and how sure they are;
- asking_fee and salary_ask: what he costs to buy and to keep (null = unknown).

Scope:
- {$scopeInstruction}

Task:
- rank the supplied candidates by future growth potential and club fit;
- prefer young players with a large potential_gap at a reasonable cost;
- weigh asking_fee and salary_ask against budget: a great player we cannot afford ranks lower;
- treat a candidate matching requested_roles as a better fit than an equally good one who does not;
- low scout_efficiency means less certainty: stay more cautious in ai_reason and ai_score;
- ai_reason must be short and concrete, and must cite the number that decided the rank
  (e.g. potential_gap, age or asking_fee) — never generic praise;
- pros and cons must be specific and drawn from the data, never invented;
- ai_score must be 0..100;
- ranked array must include only supplied player_id values;
- ranked array must contain at most {$desired} candidates;
- scout detail tier is {$tier}/4: low tiers need terse reasons; high tiers may include more concrete pros and cons;
- sort highest ai_score first.

Output schema:
{
  "summary": "short overall note",
  "ranked": [
    {
      "player_id": 123,
      "ai_rank": 1,
      "ai_score": 94,
      "ai_reason": "short reason",
      "pros": ["..."],
      "cons": ["..."]
    }
  ]
}

Data:
{$json}
PROMPT;
    }

    private static function callModel(string $prompt): string
    {
        $payload = json_encode([
            'model'  => self::model(),
            'prompt' => $prompt,
            'stream' => false,
            'format' => 'json',
            'options' => [
                'temperature' => 0.15,
                'top_p' => 0.80,
                'num_predict' => 900,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $handle = curl_init(self::endpoint());
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT_MS => self::timeoutMs(),
            CURLOPT_RETURNTRANSFER => true,
        ]);

        $response = curl_exec($handle);
        $err = curl_error($handle);
        curl_close($handle);

        if ($response === false || $err !== '') {
            return '';
        }

        $decoded = json_decode((string) $response, true);
        if (is_array($decoded) && isset($decoded['response']) && is_string($decoded['response'])) {
            return trim($decoded['response']);
        }

        return trim((string) $response);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseJson(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/(\{[\s\S]*\})/m', $raw, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $ranked
     * @param array<int, array<string, mixed>> $candidates
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeRanked(array $ranked, array $candidates): array
    {
        $candidateMap = [];
        foreach ($candidates as $candidate) {
            $playerId = (int) ($candidate['player_id'] ?? 0);
            if ($playerId > 0) {
                $candidateMap[$playerId] = $candidate;
            }
        }

        $out = [];
        $seen = [];
        $rank = 1;
        foreach ($ranked as $item) {
            $playerId = (int) ($item['player_id'] ?? 0);
            if ($playerId <= 0 || isset($seen[$playerId]) || !isset($candidateMap[$playerId])) {
                continue;
            }
            $seen[$playerId] = true;
            $base = $candidateMap[$playerId];
            $aiScore = max(0, min(100, (int) ($item['ai_score'] ?? $base['ai_score'] ?? $base['score'] ?? 0)));
            $reason = trim((string) ($item['ai_reason'] ?? $base['ai_reason'] ?? $base['reason_text'] ?? ''));
            if ($reason === '') {
                $reason = Yii::t('app', 'Interesting prospect.');
            }
            $out[] = [
                'player_id' => $playerId,
                'ai_rank' => max(1, (int) ($item['ai_rank'] ?? $rank)),
                'ai_score' => $aiScore,
                'ai_reason' => mb_substr($reason, 0, 255),
                'pros' => array_values(array_filter(array_map('strval', (array) ($item['pros'] ?? [])))),
                'cons' => array_values(array_filter(array_map('strval', (array) ($item['cons'] ?? [])))),
            ];
            $rank++;
        }

        if (empty($out)) {
            return self::fallbackRanked($candidates);
        }

        usort($out, static function (array $a, array $b): int {
            $ra = $a['ai_rank'];
            $rb = $b['ai_rank'];
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return $b['ai_score'] <=> $a['ai_score'];
        });

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $candidates
     * @return array<int, array<string, mixed>>
     */
    private static function fallbackRanked(array $candidates): array
    {
        usort($candidates, static function (array $a, array $b): int {
            $sa = (int) ($a['score'] ?? 0);
            $sb = (int) ($b['score'] ?? 0);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }

            $ga = (int) ($a['potential_gap'] ?? 0);
            $gb = (int) ($b['potential_gap'] ?? 0);
            if ($ga !== $gb) {
                return $gb <=> $ga;
            }

            $ra = (int) ($a['readiness'] ?? 0);
            $rb = (int) ($b['readiness'] ?? 0);
            if ($ra !== $rb) {
                return $rb <=> $ra;
            }

            return ((int) ($a['age'] ?? 99)) <=> ((int) ($b['age'] ?? 99));
        });

        $rank = 1;
        $out = [];
        foreach ($candidates as $candidate) {
            $reason = trim((string) ($candidate['reason_text'] ?? ''));
            if ($reason === '') {
                $reason = Yii::t('app', 'Interesting prospect.');
            }
            $out[] = [
                'player_id' => (int) ($candidate['player_id'] ?? 0),
                'ai_rank' => $rank++,
                'ai_score' => max(0, min(100, (int) ($candidate['score'] ?? 0))),
                'ai_reason' => mb_substr($reason, 0, 255),
                'pros' => array_values((array) ($candidate['strengths'] ?? [])),
                'cons' => array_values((array) ($candidate['weaknesses'] ?? [])),
            ];
        }

        return $out;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $v = getenv($name);
        if ($v === false || $v === '') {
            return $default;
        }
        $v = strtolower(trim((string) $v));
        if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        return $default;
    }
}
