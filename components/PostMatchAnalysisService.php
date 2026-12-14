<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\FixtureOpponentAnalysis;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Staff;
use app\models\Team;
use Yii;

/**
 * SIP-0211 Part A — post-match analysis produced by the ASSISTANT COACH.
 *
 * Mirrors OpponentAnalysisService but runs AFTER the game: it reads the real
 * match events (goals, shots, saves, midfield duels, possession) and produces a
 * reading of what happened. Depth is bound to the assistant coach tier (0-4).
 * A deterministic summary is always available; the richer LLM narrative is
 * generated on demand via PostMatchAnalysisJob.
 */
class PostMatchAnalysisService
{
    public static function hasCurrentStatistics(?string $payload): bool
    {
        $data = json_decode($payload ?? '', true);
        return is_array($data) && ($data['facts']['statistics_version'] ?? null) === 2;
    }

    /** @param array<array<string,mixed>> $events */
    public static function phaseFacts(array $events): array
    {
        $midfield = ['home' => 0, 'away' => 0];
        $attacks = ['home' => 0, 'away' => 0];
        $covered = [];
        $hasStats = false;
        $missingStats = false;
        $key = static fn(array $event): string => (int) ($event['minute'] ?? 0) . ':' . (int) ($event['added_minute'] ?? 0);
        foreach ($events as $event) {
            $detail = json_decode((string) ($event['detail'] ?? ''), true);
            $stats = is_array($detail) ? ($detail['match_stats'] ?? null) : null;
            if (!is_array($stats) || ($stats['version'] ?? null) !== 1 || isset($covered[$key($event)])) {
                continue;
            }
            $hasStats = true;
            $covered[$key($event)] = true;
            $winner = $stats['midfield_winner'] ?? '';
            $attacker = $stats['attack_side'] ?? '';
            if (is_string($winner) && isset($midfield[$winner])) {
                $midfield[$winner]++;
            }
            if (is_string($attacker) && isset($attacks[$attacker])) {
                $attacks[$attacker]++;
            }
        }
        // Historical shots and selected attacks are real; ambient commentary is not.
        foreach ($events as $event) {
            $side = $event['team_side'] ?? '';
            if (!is_string($side) || !isset($attacks[$side])) {
                continue;
            }
            $detail = json_decode((string) ($event['detail'] ?? ''), true);
            $detail = is_array($detail) ? $detail : [];
            $type = $event['type'] ?? '';
            $setPiece = in_array($detail['origin'] ?? '', ['corner', 'freekick', 'penalty'], true);
            if (isset($covered[$key($event)]) && !$setPiece) {
                continue;
            }
            if (!$setPiece && in_array($type, ['possession_control', 'midfield_duel', 'attack_attempt', 'goal', 'gk_save', 'near_miss', 'shot_on_goal'], true)) {
                $missingStats = true;
            }
            if (in_array($type, ['goal', 'gk_save', 'near_miss', 'shot_on_goal'], true)
                || ($type === 'attack_attempt' && (($detail['attack_lane_source'] ?? '') === 'selected'
                    || $setPiece))) {
                $attacks[$side]++;
            }
        }
        return ['midfield' => $hasStats && !$missingStats ? $midfield : null, 'attacks' => $attacks];
    }

    /**
     * Go records one terminal outcome for each resolved conclusion.
     *
     * @param array<string,int> $counts
     * @return array{total:int,on_target:int,near_misses:int,saved:int}
     */
    public static function resolvedShotFacts(array $counts): array
    {
        $goals = (int) ($counts[MatchEvent::TYPE_GOAL] ?? 0);
        $saved = (int) ($counts[MatchEvent::TYPE_GK_SAVE] ?? 0);
        $near = (int) ($counts[MatchEvent::TYPE_NEAR_MISS] ?? 0);
        $legacyOnTarget = (int) ($counts[MatchEvent::TYPE_SHOT_ON_GOAL] ?? 0);
        $onTarget = $goals + $saved + $legacyOnTarget;

        return [
            'total' => $onTarget + $near,
            'on_target' => $onTarget,
            'near_misses' => $near,
            'saved' => $saved,
        ];
    }

    public static function resolveTeam(Fixture $fixture, string $side): Team
    {
        return $side === 'away' ? $fixture->awayTeam : $fixture->homeTeam;
    }

    public static function resolveUserSide(Fixture $fixture, ?Team $userTeam): string
    {
        if ($userTeam && (int) $fixture->away_team_id === (int) $userTeam->id) {
            return 'away';
        }
        return 'home';
    }

    private static function resolveAssistant(Team $team): ?Staff
    {
        return Staff::findOne(['team_id' => $team->id, 'role' => Staff::ROLE_ASSISTANT_COACH]);
    }

    /** Same tiering as the pre-match analyst: 0 (none) → 4 (elite). */
    private static function detailTier(int $efficiency): int
    {
        return Staff::efficiencyTier($efficiency);
    }

    /**
     * Aggregate the real match events for the analysed side and its opponent.
     *
     * @return array<string,mixed>
     */
    public static function gatherFacts(Fixture $fixture, string $side): array
    {
        $oppSide = $side === 'home' ? 'away' : 'home';
        $isHome  = $side === 'home';

        $counts = ['home' => [], 'away' => []];
        $rows = MatchEvent::find()
            ->select(['team_side', 'type', 'c' => 'COUNT(*)'])
            ->where(['fixture_id' => (int) $fixture->id])
            ->andWhere(['in', 'team_side', ['home', 'away']])
            ->groupBy(['team_side', 'type'])
            ->asArray()
            ->all();
        foreach ($rows as $r) {
            $counts[(string) $r['team_side']][(string) $r['type']] = (int) $r['c'];
        }

        $goalsFor     = (int) ($isHome ? ($fixture->home_score ?? 0) : ($fixture->away_score ?? 0));
        $goalsAgainst = (int) ($isHome ? ($fixture->away_score ?? 0) : ($fixture->home_score ?? 0));

        $state = MatchState::findOne(['fixture_id' => (int) $fixture->id]);
        $homeTicks = (int) ($state->home_possession_ticks ?? 0);
        $awayTicks = (int) ($state->away_possession_ticks ?? 0);
        $totalTicks = $homeTicks + $awayTicks;
        $possession = 50;
        if ($totalTicks > 0) {
            $mine = $isHome ? $homeTicks : $awayTicks;
            $possession = (int) round($mine / $totalTicks * 100);
        }

        $mine = $counts[$side] ?? [];
        $opp  = $counts[$oppSide] ?? [];
        $mineShots = self::resolvedShotFacts($mine);
        $oppShots = self::resolvedShotFacts($opp);
        $phases = self::phaseFacts(MatchEvent::find()
            ->select(['minute', 'added_minute', 'type', 'team_side', 'detail'])
            ->where(['fixture_id' => (int) $fixture->id])->orderBy(['id' => SORT_ASC])->asArray()->all());

        $mineStrength = FormationStrengthHelper::forFixtureSide($fixture, $state, $side);
        $oppStrength = FormationStrengthHelper::forFixtureSide($fixture, $state, $oppSide);

        $tacticalTimeline = [];
        $tacticalEvents = MatchEvent::find()
            ->where([
                'fixture_id' => (int) $fixture->id,
                'team_side' => $side,
            ])
            ->andWhere(['in', 'type', [MatchEvent::TYPE_TACTIC_CHANGE, 'effort_change']])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        foreach ($tacticalEvents as $event) {
            $detail = $event->getDetailArray();
            $entry = [
                'minute' => (int) $event->minute,
                'type' => (string) $event->type,
            ];
            if ($event->type === MatchEvent::TYPE_TACTIC_CHANGE) {
                $entry['style'] = (string) ($detail['tactic'] ?? '');
                $entry['trained_tactic'] = (string) ($detail['trained_tactic'] ?? '');
                $entry['marking'] = (string) ($detail['marking'] ?? '');
                $entry['offside_trap'] = !empty($detail['offside_trap']);
            } else {
                $entry['effort_level'] = (int) ($detail['effort_level'] ?? 50);
            }
            $tacticalTimeline[] = $entry;
        }

        return [
            'result'         => $goalsFor > $goalsAgainst ? 'win' : ($goalsFor < $goalsAgainst ? 'loss' : 'draw'),
            'goals_for'      => $goalsFor,
            'goals_against'  => $goalsAgainst,
            'possession'     => $possession,
            'shots'          => $mineShots['total'],
            'shots_on_target'=> $mineShots['on_target'],
            'near_misses'    => $mineShots['near_misses'],
            'saves_made'     => $oppShots['saved'],
            'saves_conceded' => $mineShots['saved'],
            'statistics_version' => 2,
            'midfield_wins'  => $phases['midfield'][$side] ?? null,
            'attacks'        => $phases['attacks'][$side],
            'opp_shots'      => $oppShots['total'],
            'opp_shots_on_target' => $oppShots['on_target'],
            'opp_near_misses' => $oppShots['near_misses'],
            'opp_midfield'   => $phases['midfield'][$oppSide] ?? null,
            'opp_attacks'    => $phases['attacks'][$oppSide],
            'strength'       => [
                'overall' => (int) ($mineStrength['overall'] ?? 0),
                'gk' => (int) ($mineStrength['dept']['GK'] ?? 0),
                'defence' => (int) ($mineStrength['dept']['DF'] ?? 0),
                'midfield' => (int) ($mineStrength['dept']['MF'] ?? 0),
                'attack' => (int) ($mineStrength['dept']['FW'] ?? 0),
            ],
            'opponent_strength' => [
                'overall' => (int) ($oppStrength['overall'] ?? 0),
                'gk' => (int) ($oppStrength['dept']['GK'] ?? 0),
                'defence' => (int) ($oppStrength['dept']['DF'] ?? 0),
                'midfield' => (int) ($oppStrength['dept']['MF'] ?? 0),
                'attack' => (int) ($oppStrength['dept']['FW'] ?? 0),
            ],
            'tactical_timeline' => $tacticalTimeline,
        ];
    }

    /**
     * Deterministic post-match reading. Always available (no LLM), depth by tier.
     */
    public static function buildSummary(array $facts, int $tier, ?string $lang = null): string
    {
        $lang = $lang ?: (string) (Yii::$app->language ?? 'it-IT');
        $resultLabel = match ($facts['result']) {
            'win'  => Yii::t('app', 'a win', [], $lang),
            'loss' => Yii::t('app', 'a defeat', [], $lang),
            default => Yii::t('app', 'a draw', [], $lang),
        };

        $parts = [];
        $parts[] = Yii::t('app', 'Final result: {gf}-{ga} ({res}).', [
            'gf' => $facts['goals_for'], 'ga' => $facts['goals_against'], 'res' => $resultLabel,
        ], $lang);

        if ($tier >= 1) {
            $midEdge = $facts['possession'] >= 50
                ? Yii::t('app', 'We controlled the midfield', [], $lang)
                : Yii::t('app', 'We struggled in midfield', [], $lang);
            $parts[] = Yii::t('app', '{mid} ({poss}% possession).', ['mid' => $midEdge, 'poss' => $facts['possession']], $lang);
        }
        if ($tier >= 2) {
            $parts[] = Yii::t('app', 'Attacking output: {shots} attempts, {on} on target ({goals} goals); near misses: {nm}.', [
                'shots' => $facts['shots'],
                'on' => $facts['shots_on_target'],
                'goals' => $facts['goals_for'],
                'nm' => $facts['near_misses'],
            ], $lang);
        }
        if ($tier >= 3) {
            $parts[] = Yii::t('app', 'Defensively we conceded {opp} attempts, {on} on target; saves by our keeper: {saves}.', [
                'opp' => $facts['opp_shots'],
                'on' => $facts['opp_shots_on_target'],
                'saves' => $facts['saves_made'],
            ], $lang);
        }

        return implode(' ', $parts);
    }

    /**
     * @return array<string,mixed>
     */
    public static function build(Fixture $fixture, string $side, bool $askAi = false, ?Team $assistantTeam = null, ?string $lang = null): array
    {
        $side = $side === 'away' ? 'away' : 'home';
        $team = self::resolveTeam($fixture, $side);
        $assistant = self::resolveAssistant($assistantTeam ?? $team);
        $lang = $lang ?: (string) (Yii::$app->language ?? 'it-IT');
        $tier = self::detailTier((int) ($assistant?->efficiency ?? 0));

        $facts = self::gatherFacts($fixture, $side);
        $summary = self::buildSummary($facts, max(1, $tier), $lang);

        $llm = [
            'enabled'   => false,
            'requested' => $askAi,
            'status'    => 'disabled',
            'model'     => LlmConfig::analysisModel(),
            'narrative' => '',
        ];
        if ($askAi && $tier > 0) {
            $llm = self::askAi($facts, $tier, $lang);
        }

        return [
            'side'       => $side,
            'available'  => (int) $fixture->status === Fixture::STATUS_FINISHED,
            'team_id'    => (int) $team->id,
            'team_name'  => (string) $team->name,
            'assistant'  => [
                'name'        => $assistant ? (string) $assistant->name : '',
                'efficiency'  => (int) ($assistant?->efficiency ?? 0),
                'detail_tier' => $tier,
                'present'     => $assistant !== null,
            ],
            'facts'   => $facts,
            'summary' => $summary,
            'llm'     => $llm,
        ];
    }

    /**
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    private static function askAi(array $facts, int $tier, string $lang): array
    {
        $base = [
            'enabled'   => true,
            'requested' => true,
            'status'    => 'failed',
            'model'     => LlmConfig::analysisModel(),
            'narrative' => '',
        ];
        if (!CommentaryTemplateService::llmEnabled()) {
            $base['status'] = 'disabled';
            $base['enabled'] = false;
            return $base;
        }

        $prompt = self::buildPrompt($facts, $tier, $lang);
        $raw = self::callModel($prompt);
        $parsed = json_decode($raw, true);
        if (!is_array($parsed) || empty($parsed['narrative'])) {
            return $base;
        }
        $base['status'] = 'ready';
        $base['narrative'] = trim((string) $parsed['narrative']);
        return $base;
    }

    /**
     * @param array<string,mixed> $facts
     */
    private static function buildPrompt(array $facts, int $tier, string $lang): string
    {
        $langName = str_starts_with($lang, 'en') ? 'English' : 'Italian';
        // The assistant's tier buys depth, not just length: a weak assistant reads the
        // scoreline, a top one debriefs the phases and looks ahead to the next match.
        $depth = match (true) {
            $tier >= 4 => 'a deep debrief: compare department matchups, identify the decisive tactical periods, evaluate chance creation and finishing, and close with two concrete corrections for the next match',
            $tier === 3 => 'a detailed tactical read covering department matchups, the midfield battle, attacking output, defensive solidity and one concrete correction',
            $tier === 2 => 'a short read of the result and of how well we created chances',
            default => 'a short 2-3 sentence read of the result',
        };
        $factsJson = json_encode($facts, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
You are the assistant coach, debriefing your manager right after our match.
Write your answer in {$langName}.

Give {$depth}.

What the numbers mean (all from our team's point of view):
- result, goals_for, goals_against: the final score.
- possession: our share of the ball, in percent.
- shots: all our resolved attempts; shots_on_target: goals plus shots saved by their keeper; near_misses: attempts off target.
- saves_made: saves by OUR keeper; saves_conceded: our shots their keeper saved.
- midfield_wins vs opp_midfield: midfield duels won by us and by them.
- null midfield values mean the historical match did not record real duel outcomes: NEVER infer duel wins from commentary or treat null as zero.
- attacks: our attacking moves; opp_shots: all their resolved attempts; opp_shots_on_target: their goals plus saves by our keeper.
- strength and opponent_strength: stable formation-snapshot values by department.
- tactical_timeline: our actual in-match style and effort commands, with their minute.

Rules:
- Use ONLY the facts below. They contain no player names: never invent players, goalscorers or events.
- Speak as "we"/"us", talking to the manager. No greetings, no sign-off.
- Do NOT quote exact numbers, counts or percentages — the manager already sees them in a table
  next to your text. Turn the figures into WORDS: "we dominated midfield", "our possession was
  sterile", "their keeper was decisive", "our defence was overrun". Describe who controlled what
  and what failed, not the digits. (This also avoids mistranslating stat names.)
- Read the facts against each other: possession without attempts is sterile; compare our attack
  with their defence and our defence with their attack. Use tactical timing, but never claim
  that one command caused a goal when the data only shows chronological proximity.
- Be honest about a bad performance; do not spin a defeat as a good day.
- One coherent paragraph, no bullet points, no markdown.

Match facts:
{$factsJson}

Return strict JSON: {"narrative": "..."}
PROMPT;
    }

    private static function callModel(string $prompt): string
    {
        $payload = json_encode([
            'model' => LlmConfig::analysisModel(),
            'prompt' => $prompt,
            'stream' => false,
            'format' => 'json',
            // 320 was enough for the old 2-3 sentence read, not for a tier-4 debrief.
            'options' => ['temperature' => 0.3, 'top_p' => 0.85, 'num_predict' => 600],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $handle = curl_init(LlmConfig::endpoint());
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => LlmConfig::analysisTimeoutMs(),
        ]);
        $response = curl_exec($handle);
        $err = curl_error($handle);
        if ($response === false || $err !== '') {
            Yii::warning('PostMatchAnalysis LLM call failed: ' . $err, __METHOD__);
            return '';
        }

        $decoded = json_decode((string) $response, true);
        return is_array($decoded) ? (string) ($decoded['response'] ?? '') : '';
    }

    // ── Persistence (kind = post_match) ────────────────────────────────────────

    public static function findRequest(int $fixtureId, string $side): ?FixtureOpponentAnalysis
    {
        return FixtureOpponentAnalysis::findOne([
            'fixture_id' => $fixtureId,
            'side' => $side,
            'kind' => FixtureOpponentAnalysis::KIND_POST_MATCH,
        ]);
    }

    public static function getOrCreateRequest(Fixture $fixture, string $side, int $userId): FixtureOpponentAnalysis
    {
        $row = self::findRequest((int) $fixture->id, $side);
        if ($row) {
            return $row;
        }
        $team = self::resolveTeam($fixture, $side);
        $row = new FixtureOpponentAnalysis();
        $row->fixture_id = (int) $fixture->id;
        $row->team_id = (int) $team->id;
        $row->user_id = $userId;
        $row->side = $side;
        $row->kind = FixtureOpponentAnalysis::KIND_POST_MATCH;
        $row->ai_status = FixtureOpponentAnalysis::STATUS_IDLE;
        $row->created_at = time();
        $row->updated_at = time();
        $row->save(false);
        return $row;
    }
}
