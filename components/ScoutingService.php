<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\ScoutingRecommendation;
use app\models\ScoutingReport;
use app\models\ScoutingAlert;
use app\models\ScoutingNeed;
use app\models\Staff;
use app\models\Team;
use app\models\Transfer;
use app\models\User;
use Yii;
use yii\db\ActiveQuery;
use yii\db\Expression;

class ScoutingService
{
    private const PROSPECT_REFRESH_SECONDS = 21600;
    private const PROSPECT_SUPPRESSION_SECONDS = 604800;
    private const PROSPECT_LIMIT = 8;

    /** SIP-0210 #2: hard cap on any scouting report duration (8 hours). */
    public const SCOUT_MAX_SECONDS = 8 * 3600;

    /**
     * @return string[]
     */
    public static function getNeedPositions(int $teamId): array
    {
        $rows = ScoutingNeed::find()
            ->select('position')
            ->where(['team_id' => $teamId])
            ->orderBy(['id' => SORT_ASC])
            ->column();
        $positions = array_map(static fn($p): string => strtoupper((string) $p), $rows);
        return array_values(array_unique(array_filter($positions, static fn(string $position): bool => $position !== 'ANY')));
    }

    public static function getMinimumOverall(int $teamId): int
    {
        return max(0, min(99, (int) ScoutingNeed::find()
            ->where(['team_id' => $teamId])
            ->max('min_ovr')));
    }

    /**
     * Saves max 3 distinct target positions.
     *
     * @param string[] $positions
     */
    public static function saveNeedPositions(int $teamId, array $positions): void
    {
        $allowed = ['GK', 'DF', 'MF', 'WG', 'FW'];
        $clean = [];
        foreach ($positions as $position) {
            $p = strtoupper(trim((string) $position));
            if (!in_array($p, $allowed, true)) {
                continue;
            }
            if (in_array($p, $clean, true)) {
                continue;
            }
            $clean[] = $p;
            if (count($clean) >= 3) {
                break;
            }
        }

        self::saveSearchNeed($teamId, $clean[0] ?? '', self::getMinimumOverall($teamId));
    }

    public static function saveSearchNeed(int $teamId, string $position, int $minOverall): void
    {
        $position = strtoupper(trim($position));
        if (!in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $position = 'ANY';
        }

        $minOverall = max(0, min(99, $minOverall));
        ScoutingNeed::deleteAll(['team_id' => $teamId]);
        $now = time();
        $need = new ScoutingNeed();
        $need->team_id = $teamId;
        $need->position = $position;
        $need->min_ovr = $minOverall;
        $need->created_at = $now;
        $need->save(false);
    }

    /**
     * Server-side scouting pool. Formula matches Player::getNaturalOverall().
     */
    public static function prospectQuery(int $teamId, string $position = '', int $minOverall = 0): ActiveQuery
    {
        $position = strtoupper(trim($position));
        $minOverall = max(0, min(99, $minOverall));
        $overallSql = self::naturalOverallSql('p');
        $activePoolPlayers = PlayerPool::find()
            ->select('player_id')
            ->where(['>', 'expires_at', time()]);

        $query = Player::find()
            ->alias('p')
            ->where(['p.is_youth' => 0])
            ->andWhere(['or', ['p.team_id' => null], ['!=', 'p.team_id', $teamId]])
            ->andWhere(['or', ['not', ['p.team_id' => null]], ['p.id' => $activePoolPlayers]])
            ->andWhere(['p.position' => ['GK', 'DF', 'MF', 'WG', 'FW']])
            ->with('team');

        if (in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $query->andWhere(['p.position' => $position]);
        }
        if ($minOverall > 0) {
            $query->andWhere(['>=', new Expression($overallSql), $minOverall]);
        }

        return $query
            ->orderBy(new Expression($overallSql . ' DESC'))
            ->addOrderBy(['p.name' => SORT_ASC]);
    }

    public static function naturalOverallSql(string $alias = 'p'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) {
            throw new \InvalidArgumentException('Invalid SQL alias.');
        }

        $zones = ['GK' => 10, 'DF' => 32, 'MF' => 62, 'WG' => 81, 'FW' => 92];
        $cases = [];
        foreach ($zones as $position => $zone) {
            $coeffs = PitchZoneHelper::FORMULA_2_COEFFS[$zone];
            $pdd = $position === 'WG'
                ? "CASE {$alias}.foot WHEN 'R' THEN -6 WHEN 'L' THEN 6 ELSE 4 END"
                : "CASE {$alias}.foot WHEN 'LR' THEN 7 ELSE 4 END";
            $terms = [$pdd];
            foreach (['po', 'df', 'cn', 'pa', 'rg', 'cr', 'tc', 'tr'] as $skill) {
                $terms[] = sprintf('%s.skill_%s * %.4F', $alias, $skill, (float) $coeffs[$skill]);
            }
            $cases[] = sprintf("WHEN '%s' THEN ROUND((%s) / %.4F, 0)", $position, implode(' + ', $terms), array_sum($coeffs));
        }

        return sprintf('(CASE UPPER(%s.position) %s ELSE 0 END)', $alias, implode(' ', $cases));
    }

    public static function canScout(int $teamId): bool
    {
        return Staff::find()
            ->where(['team_id' => $teamId, 'role' => Staff::ROLE_SCOUT])
            ->exists();
    }

    public static function getScoutEfficiency(int $teamId): int
    {
        $scout = Staff::findOne(['team_id' => $teamId, 'role' => Staff::ROLE_SCOUT]);
        return $scout ? (int) $scout->efficiency : 0;
    }

    public static function isPending(int $teamId, int $playerId): bool
    {
        return ScoutingReport::find()
            ->where(['team_id' => $teamId, 'player_id' => $playerId, 'status' => 'pending'])
            ->exists();
    }

    public static function queueReport(int $teamId, int $playerId): ScoutingReport
    {
        $eff  = self::getScoutEfficiency($teamId);
        // SIP-0210 #2: scouting takes at most 8h; efficiency shortens it (8h→2h).
        $hours = max(2, (int) ceil(8 - $eff / 16));

        $report = new ScoutingReport();
        $report->team_id   = $teamId;
        $report->player_id = $playerId;
        $report->status    = 'pending';
        $report->scout_eff = $eff;
        $report->ready_at  = time() + min($hours * 3600, self::SCOUT_MAX_SECONDS);
        $report->save(false);

        return $report;
    }

    public static function processReadyReports(): int
    {
        $reports = ScoutingReport::find()
            ->where(['status' => 'pending'])
            ->andWhere(['<=', 'ready_at', time()])
            ->all();

        $count = 0;
        foreach ($reports as $report) {
            $player = Player::findOne($report->player_id);
            if (!$player) {
                $report->status = 'dismissed';
                $report->save(false);
                continue;
            }

            $existingData = $report->report_text ? (json_decode((string) $report->report_text, true) ?? []) : [];
            $isGrowthScout = !empty($existingData['growth_scout']);

            if ($isGrowthScout) {
                $team = Team::findOne($report->team_id);
                $tier = self::scoutDetailTier((int) $report->scout_eff);
                $ctx = $team ? self::buildGrowthContext($player, $team, $tier) : [];

                $aiResult = ScoutingAiService::analyzeGrowth($ctx, $tier);
                $data = $existingData;
                $data['name'] = $player->name;
                $data['position'] = strtoupper((string) $player->position);
                $data['age'] = (int) $player->age;
                $data['general_skill'] = (int) $player->general_skill;
                $data['natural_overall'] = (int) round($player->getNaturalOverall());
                $data['potential_gap'] = max(0, (int) $player->potential - (int) $player->general_skill);
                $data['tier'] = $tier;
                $data['ai_analysis'] = $aiResult['analysis'];
                $data['ai_status'] = $aiResult['status'];
                $data['ai_model'] = $aiResult['model'];
                $data['strengths'] = !empty($aiResult['strengths']) ? $aiResult['strengths'] : self::buildStrengths($player);
                $data['weaknesses'] = !empty($aiResult['weaknesses']) ? $aiResult['weaknesses'] : self::buildWeaknesses($player);
                $data['growth_tips'] = $aiResult['growth_tips'];

                $report->report_text = json_encode($data, JSON_UNESCAPED_UNICODE);
                $report->potential_score = (int) $player->general_skill;
                $report->revealed_talent = strtoupper((string) $player->position);
                $report->status = 'ready';
                $report->save(false);

                WeeklyMissionService::incrementTeam((int) $report->team_id, 'scout_report');

                if ($team?->user_id) {
                    UserLanguage::run((int) $team->user_id, static fn () => NewsService::create(
                        (int) $team->user_id,
                        NewsItem::CAT_TRANSFER,
                        'S',
                        Yii::t('app', 'Growth scout report: {name}', ['name' => $player->name]),
                        Yii::t('app', 'Best growth candidate identified: {name}, {pos}, {age} years', [
                            'name' => $player->name,
                            'pos' => $player->position,
                            'age' => $player->age,
                        ]),
                        self::safeUrl('/scouting/index'),
                        1
                    ));
                }
            } else {
                $noise = (int) round(30 - $report->scout_eff * 0.25);
                $data  = self::obfuscate($player, $noise);
                $data['confidence'] = self::buildReportConfidence($player, (int) $report->scout_eff, $noise);
                $data['strengths'] = self::buildStrengths($player);
                $data['weaknesses'] = self::buildWeaknesses($player);
                $data['fit_note'] = self::buildFitNote($player);

                $report->report_text     = json_encode($data, JSON_UNESCAPED_UNICODE);
                $report->potential_score = $data['potential_score'];
                $report->revealed_talent = $data['position'];
                $report->status          = 'ready';
                $report->save(false);

                WeeklyMissionService::incrementTeam((int) $report->team_id, 'scout_report');

                $team = Team::findOne($report->team_id);
                if ($team?->user_id) {
                    UserLanguage::run((int) $team->user_id, static fn () => NewsService::create(
                        (int) $team->user_id,
                        NewsItem::CAT_TRANSFER,
                        'S',
                        Yii::t('app', 'Scout report: {name}', ['name' => $player->name]),
                        Yii::t('app', 'Estimated skill {skill} — {position}, {age} years', [
                            'skill' => $data['general_skill'],
                            'position' => $data['position'],
                            'age' => $player->age,
                        ]),
                        self::safeUrl('/scouting/report', ['id' => (int) $report->id]),
                        1
                    ));
                }
            }
            $count++;
        }

        return $count;
    }

    /**
     * @return ScoutingRecommendation[]
     */
    public static function getProspectSuggestions(int $teamId, int $limit = self::PROSPECT_LIMIT): array
    {
        self::archiveExpiredProspectSuggestions($teamId);
        if (self::shouldRefreshProspectSuggestions($teamId)) {
            self::refreshProspectSuggestionsForTeam($teamId, $limit);
        }

        $rows = ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->andWhere(['ai_status' => ['ranked', 'fallback']])
            ->with('player')
            ->all();

        usort($rows, static function (ScoutingRecommendation $a, ScoutingRecommendation $b): int {
            $rankA = (int) ($a->ai_rank ?: 9999);
            $rankB = (int) ($b->ai_rank ?: 9999);
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            $aiScoreA = (int) ($a->ai_score ?: $a->score);
            $aiScoreB = (int) ($b->ai_score ?: $b->score);
            if ($aiScoreA !== $aiScoreB) {
                return $aiScoreB <=> $aiScoreA;
            }

            $scoreA = (int) $a->score;
            $scoreB = (int) $b->score;
            if ($scoreA !== $scoreB) {
                return $scoreB <=> $scoreA;
            }

            $confA = (int) $a->confidence;
            $confB = (int) $b->confidence;
            if ($confA !== $confB) {
                return $confB <=> $confA;
            }

            $expA = (int) ($a->expires_at ?? 0);
            $expB = (int) ($b->expires_at ?? 0);
            if ($expA !== $expB) {
                return $expA <=> $expB;
            }

            return ((int) $a->player_id) <=> ((int) $b->player_id);
        });

        return array_slice($rows, 0, $limit);
    }

    public static function archiveExpiredProspectSuggestions(?int $teamId = null): int
    {
        $condition = ['and',
            ['status' => ScoutingRecommendation::STATUS_ACTIVE],
            ['not', ['expires_at' => null]],
            ['<=', 'expires_at', time()],
        ];
        if ($teamId !== null) {
            $condition[] = ['team_id' => $teamId];
        }

        return ScoutingRecommendation::deleteAll($condition);
    }

    public static function shouldRefreshProspectSuggestions(int $teamId, int $maxAgeSeconds = self::PROSPECT_REFRESH_SECONDS): bool
    {
        $latest = ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->andWhere(['>', 'expires_at', time()])
            ->max('updated_at');

        return $latest === null || ((int) $latest) <= 0 || (time() - (int) $latest) >= $maxAgeSeconds;
    }

    public static function refreshProspectSuggestionsForAllTeams(int $limit = self::PROSPECT_LIMIT): int
    {
        $count = 0;
        $teams = Team::find()
            ->where(['not', ['user_id' => null]])
            ->andWhere(['is_cpu' => 0])
            ->all();

        foreach ($teams as $team) {
            $count += self::refreshProspectSuggestionsForTeam((int) $team->id, $limit);
        }

        return $count;
    }

    public static function queueAiRankingJobsForAllTeams(int $limit = self::PROSPECT_LIMIT): int
    {
        $queued = 0;
        $teams = Team::find()
            ->where(['not', ['user_id' => null]])
            ->andWhere(['is_cpu' => 0])
            ->all();

        foreach ($teams as $team) {
            if (self::queueAiRankingJobForTeam((int) $team->id, $limit)) {
                $queued++;
            }
        }

        return $queued;
    }

    public static function queueAiRankingJobForTeam(int $teamId, int $limit = self::PROSPECT_LIMIT): bool
    {
        if (!self::canScout($teamId)) {
            return false;
        }

        $hasShortlist = ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->exists();
        if (!$hasShortlist) {
            self::refreshProspectSuggestionsForTeam($teamId, $limit);
        }

        $job = new \app\jobs\RankScoutingProspectsJob();
        $job->teamId = $teamId;
        $job->limit = $limit;

        if (Yii::$app->has('queue')) {
            $queue = Yii::$app->get('queue');
            if ($queue instanceof \yii\queue\Queue) {
                $queue->push($job);
                return true;
            }
        }

        return self::rankProspectsForTeam($teamId, $limit) > 0;
    }

    public static function rankProspectsForTeam(int $teamId, int $limit = self::PROSPECT_LIMIT): int
    {
        if (!self::canScout($teamId)) {
            return 0;
        }

        $suggestions = self::getActiveProspectSuggestions($teamId, $limit);
        if (empty($suggestions)) {
            self::refreshProspectSuggestionsForTeam($teamId, $limit);
            $suggestions = self::getActiveProspectSuggestions($teamId, $limit);
        }

        if (empty($suggestions)) {
            return 0;
        }

        $team = Team::findOne($teamId);
        if (!$team) {
            return 0;
        }

        $payload = self::buildAiRankingPayload($team, $suggestions);
        $result = ScoutingAiService::rankProspects($payload['context'], $payload['candidates']);

        return self::applyAiRanking($teamId, $suggestions, $result);
    }

    public static function rankSuggestion(int $teamId, int $suggestionId): int
    {
        if (!self::canScout($teamId)) {
            return 0;
        }

        $suggestion = ScoutingRecommendation::find()
            ->where([
                'id' => $suggestionId,
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->with('player')
            ->one();
        if (!$suggestion || !$suggestion->player) {
            return 0;
        }

        $team = Team::findOne($teamId);
        if (!$team) {
            return 0;
        }

        $payload = self::buildAiRankingPayload($team, [$suggestion]);
        $result = ScoutingAiService::rankProspects($payload['context'], $payload['candidates']);
        return self::applyAiRanking($teamId, [$suggestion], $result);
    }

    /**
     * Runs a contextual AI ranking on one completed report and stores the result
     * inside report_text so archived reports keep their analysis.
     *
     * @return array{status:string, model:string, summary:string, ranked:array<int, array<string, mixed>>, raw?:string}
     */
    public static function rankReport(int $teamId, ScoutingReport $report): array
    {
        $team = Team::findOne($teamId);
        $player = $report->player ?: Player::findOne((int) $report->player_id);
        if (!$team || !$player) {
            return [
                'status' => 'fallback',
                'model' => 'fallback',
                'summary' => Yii::t('app', 'Prospect not available.'),
                'ranked' => [],
            ];
        }

        $data = $report->report_text ? (json_decode((string) $report->report_text, true) ?? []) : [];
        $candidate = [
            'player_id' => (int) $player->id,
            'name' => (string) ($data['name'] ?? $player->name),
            'position' => strtoupper((string) ($data['position'] ?? $player->position)),
            'age' => (int) ($data['age'] ?? $player->age),
            'natural_overall' => (int) ($data['natural_overall'] ?? $player->getNaturalOverall()),
            'general_skill' => (int) ($data['general_skill'] ?? $player->general_skill),
            'potential_gap' => max(0, (int) $player->potential - (int) $player->general_skill),
            'readiness' => (int) round(((int) $player->form + (int) $player->freshness + (int) $player->condition) / 3),
            'score' => (int) ($report->potential_score ?: $player->general_skill),
            'confidence' => (int) ($data['confidence'] ?? 0),
            'asking_fee' => null,
            'salary_ask' => null,
            'source_type' => 'report',
            'source_ref_id' => (int) $report->id,
            'reason_text' => (string) ($data['note'] ?? Yii::t('app', 'Interesting prospect.')),
            'strengths' => (array) ($data['strengths'] ?? []),
            'weaknesses' => (array) ($data['weaknesses'] ?? []),
            'fit_note' => (string) ($data['fit_note'] ?? ''),
        ];

        $context = [
            'team' => [
                'id' => (int) $team->id,
                'name' => (string) $team->name,
            ],
            'scout_efficiency' => self::getScoutEfficiency((int) $team->id),
            'requested_roles' => self::getNeedPositions((int) $team->id),
            'budget' => (int) $team->budget,
            'language' => self::teamLanguage($team),
        ];

        $result = ScoutingAiService::rankProspects($context, [$candidate]);
        $ranked = $result['ranked'][0] ?? [];
        $data['ai_analysis'] = [
            'status' => $result['status'],
            'model' => $result['model'],
            'summary' => $result['summary'],
            'score' => (int) ($ranked['ai_score'] ?? $candidate['score']),
            'reason' => (string) ($ranked['ai_reason'] ?? $candidate['reason_text']),
            'pros' => array_values(array_filter(array_map('strval', (array) ($ranked['pros'] ?? [])))),
            'cons' => array_values(array_filter(array_map('strval', (array) ($ranked['cons'] ?? [])))),
            'ranked_at' => time(),
        ];
        $report->report_text = json_encode($data, JSON_UNESCAPED_UNICODE);
        $report->save(false, ['report_text']);

        return $result;
    }

    /**
     * @return ScoutingRecommendation[]
     */
    public static function getActiveProspectSuggestions(int $teamId, int $limit = self::PROSPECT_LIMIT): array
    {
        return ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->with('player')
            ->orderBy(['score' => SORT_DESC, 'id' => SORT_ASC])
            ->limit($limit)
            ->all();
    }

    /**
     * @param ScoutingRecommendation[] $suggestions
     * @return array{context: array<string, mixed>, candidates: array<int, array<string, mixed>>}
     */
    public static function buildAiRankingPayload(Team $team, array $suggestions): array
    {
        $needs = self::getNeedPositions((int) $team->id);
        $tier = self::scoutDetailTier(self::getScoutEfficiency((int) $team->id));
        $candidates = [];
        foreach ($suggestions as $suggestion) {
            $player = $suggestion->player;
            if (!$player) {
                continue;
            }
            $meta = $suggestion->reason_json ? (json_decode($suggestion->reason_json, true) ?? []) : [];
            $candidates[] = [
                'player_id' => (int) $suggestion->player_id,
                'name' => $player->name,
                'position' => strtoupper((string) $player->position),
                'age' => (int) $player->age,
                'natural_overall' => (int) round($player->getNaturalOverall()),
                'general_skill' => (int) $player->general_skill,
                'potential_gap' => max(0, (int) $player->potential - (int) $player->general_skill),
                'readiness' => (int) round(((int) $player->form + (int) $player->freshness + (int) $player->condition) / 3),
                'score' => (int) $suggestion->score,
                'confidence' => (int) $suggestion->confidence,
                'asking_fee' => $suggestion->asking_fee !== null ? (int) $suggestion->asking_fee : null,
                'salary_ask' => $suggestion->salary_ask !== null ? (int) $suggestion->salary_ask : null,
                'source_type' => $suggestion->source_type,
                'source_ref_id' => $suggestion->source_ref_id,
                'reason_text' => $suggestion->reason_text,
                'strengths' => (array) ($meta['strengths'] ?? []),
                'weaknesses' => (array) ($meta['weaknesses'] ?? []),
                'fit_note' => (string) ($meta['fit_note'] ?? ''),
            ];
        }

        return [
            'context' => [
                'team' => [
                    'id' => (int) $team->id,
                    'name' => (string) $team->name,
                ],
                'scout_efficiency' => self::getScoutEfficiency((int) $team->id),
                'scout_tier' => $tier,
                'desired_candidates' => self::aiCandidateLimitForTier($tier),
                'requested_roles' => $needs,
                'minimum_overall' => self::getMinimumOverall((int) $team->id),
                'budget' => (int) $team->budget,
                'language' => self::teamLanguage($team),
            ],
            'candidates' => $candidates,
        ];
    }

    /**
     * The scout's notes are read by the manager, so they must be written in the owner's
     * language: the AI ranking runs in the queue, where Yii::$app->language is the CLI
     * default rather than the user's preference.
     */
    private static function teamLanguage(Team $team): string
    {
        $userId = (int) ($team->user_id ?? 0);
        $lang = $userId > 0
            ? (string) (User::find()->select('language')->where(['id' => $userId])->scalar() ?: '')
            : '';

        return $lang !== '' ? $lang : (string) (Yii::$app->language ?? 'it-IT');
    }

    /**
     * @param ScoutingRecommendation[] $suggestions
     * @param array{status:string, model:string, summary:string, ranked:array<int, array<string, mixed>>, raw?:string} $result
     */
    public static function applyAiRanking(int $teamId, array $suggestions, array $result): int
    {
        $map = [];
        foreach ($result['ranked'] as $ranked) {
            $playerId = (int) ($ranked['player_id'] ?? 0);
            if ($playerId <= 0) {
                continue;
            }
            $map[$playerId] = $ranked;
        }

        $tier = self::scoutDetailTier(self::getScoutEfficiency($teamId));
        $detailLimit = max(0, $tier - 1);
        $updated = 0;
        $rank = 1;
        foreach ($suggestions as $suggestion) {
            $playerId = (int) $suggestion->player_id;
            if (!isset($map[$playerId])) {
                $suggestion->delete();
                continue;
            }
            $ranked = $map[$playerId];
            $aiRank = (int) ($ranked['ai_rank'] ?? $rank);
            $aiScore = (int) ($ranked['ai_score'] ?? $suggestion->score);
            $aiReason = (string) ($ranked['ai_reason'] ?? '');
            $pros = array_slice(array_values(array_filter(array_map('strval', (array) ($ranked['pros'] ?? [])))), 0, $detailLimit);
            $cons = array_slice(array_values(array_filter(array_map('strval', (array) ($ranked['cons'] ?? [])))), 0, $detailLimit);

            $suggestion->ai_rank = max(1, $aiRank);
            $suggestion->ai_score = max(0, min(100, $aiScore));
            $suggestion->ai_reason = mb_substr(trim($aiReason) !== '' ? trim($aiReason) : $suggestion->reason_text, 0, 255);
            $suggestion->ai_payload_json = json_encode([
                'summary' => $result['summary'],
                'pros' => $pros,
                'cons' => $cons,
                'fallback' => $result['status'] !== 'ranked',
            ], JSON_UNESCAPED_UNICODE);
            $suggestion->ai_model = $result['model'];
            $suggestion->ai_status = $result['status'];
            $suggestion->ai_ranked_at = time();
            $suggestion->status = ScoutingRecommendation::STATUS_ACTIVE;
            $suggestion->save(false, ['ai_rank', 'ai_score', 'ai_reason', 'ai_payload_json', 'ai_model', 'ai_status', 'ai_ranked_at', 'status', 'updated_at']);
            $updated++;
            $rank++;
        }

        $team = Team::findOne($teamId);
        if ($team?->user_id) {
            $summary = trim($result['summary']);
            UserLanguage::run((int) $team->user_id, static fn () => NewsService::create(
                (int) $team->user_id,
                NewsItem::CAT_TRANSFER,
                'S',
                Yii::t('app', 'AI scouting shortlist ready'),
                $summary !== '' ? $summary : Yii::t('app', 'AI scouting ranking completed.'),
                self::safeUrl('/scouting/index'),
                1
            ));
        }

        return $updated;
    }

    public static function refreshProspectSuggestionsForTeam(int $teamId, int $limit = self::PROSPECT_LIMIT): int
    {
        $team = Team::findOne($teamId);
        if (!$team || !self::canScout($teamId)) {
            ScoutingRecommendation::deleteAll([
                'team_id' => $teamId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ]);
            return 0;
        }

        $needs = self::getNeedPositions($teamId);
        if (empty($needs)) {
            $needs = ['GK', 'DF', 'MF', 'WG', 'FW'];
        }

        ScoutingRecommendation::deleteAll([
            'team_id' => $teamId,
            'status' => ScoutingRecommendation::STATUS_ACTIVE,
        ]);

        $scoutEff = self::getScoutEfficiency($teamId);
        $candidates = self::buildProspectCandidates($team, $needs, $scoutEff, max($limit * 4, 16));
        $saved = 0;
        foreach (array_slice($candidates, 0, $limit) as $candidate) {
            $row = new ScoutingRecommendation();
            $row->team_id = $teamId;
            $row->player_id = (int) $candidate['player_id'];
            $row->source_type = (string) $candidate['source_type'];
            $row->source_ref_id = $candidate['source_ref_id'] !== null ? (int) $candidate['source_ref_id'] : null;
            $row->score = (int) $candidate['score'];
            $row->confidence = (int) $candidate['confidence'];
            $row->reason_text = (string) $candidate['reason_text'];
            $row->reason_json = json_encode($candidate['reason_json'], JSON_UNESCAPED_UNICODE);
            $row->asking_fee = $candidate['asking_fee'] !== null ? (int) $candidate['asking_fee'] : null;
            $row->salary_ask = $candidate['salary_ask'] !== null ? (int) $candidate['salary_ask'] : null;
            $row->expires_at = $candidate['expires_at'] !== null ? (int) $candidate['expires_at'] : null;
            $row->status = ScoutingRecommendation::STATUS_ACTIVE;
            $row->save(false);
            $saved++;
        }

        return $saved;
    }

    public static function dismissProspectSuggestion(int $teamId, int $suggestionId): void
    {
        $suggestion = ScoutingRecommendation::findOne([
            'id' => $suggestionId,
            'team_id' => $teamId,
        ]);
        if (!$suggestion) {
            return;
        }

        $suggestion->delete();
    }

    public static function markProspectSuggestionScouted(int $teamId, int $playerId): void
    {
        $suggestion = ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'player_id' => $playerId,
                'status' => ScoutingRecommendation::STATUS_ACTIVE,
            ])
            ->orderBy(['updated_at' => SORT_DESC])
            ->one();
        if (!$suggestion) {
            return;
        }

        $suggestion->delete();
    }

    public static function notifyTeamsForNewMarketPlayer(Player $player, PlayerPool $marketEntry): int
    {
        $position = strtoupper((string) $player->position);
        if (!in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            return 0;
        }

        $notified = 0;
        $humanTeams = Team::find()->where(['is_cpu' => 0])->andWhere(['not', ['user_id' => null]])->all();
        foreach ($humanTeams as $team) {
            $teamId = (int) $team->id;
            $userId = (int) ($team->user_id ?? 0);
            if ($userId <= 0) {
                continue;
            }
            if (!self::canScout($teamId)) {
                continue;
            }

            $needs = self::getNeedPositions($teamId);
            if (empty($needs) || !in_array($position, $needs, true)) {
                continue;
            }

            if (ScoutingAlert::find()->where(['team_id' => $teamId, 'player_id' => (int) $player->id])->exists()) {
                continue;
            }

            $scoutEff = self::getScoutEfficiency($teamId);
            $minInterestingSkill = max(35, (int) round(68 - ($scoutEff * 0.30)));
            if ((int) $player->general_skill < $minInterestingSkill) {
                continue;
            }

            $hitChance = max(20, min(95, (int) round(25 + ($scoutEff * 0.70))));
            if (random_int(1, 100) > $hitChance) {
                continue;
            }

            $alert = new ScoutingAlert();
            $alert->team_id = $teamId;
            $alert->player_id = (int) $player->id;
            $alert->created_at = time();
            $alert->save(false);

            UserLanguage::run($userId, static fn () => NewsService::create(
                $userId,
                NewsItem::CAT_TRANSFER,
                'S',
                Yii::t('app', 'Scout alert: {name}', ['name' => $player->name]),
                sprintf(
                    Yii::t('app', 'Interesting %s profile for your scout requests. Skill %d · Age %d · Auction base €%s.'),
                    $position,
                    (int) $player->general_skill,
                    (int) $player->age,
                    number_format((int) $marketEntry->asking_fee, 0, ',', '.')
                ),
                self::safeUrl('/transfer/market', ['tab' => 'listed', 'pos' => $position]),
                1
            ));
            $notified++;
        }

        return $notified;
    }

    // Backward compatibility alias.
    public static function notifyTeamsForNewPoolPlayer(Player $player, PlayerPool $marketEntry): int
    {
        return self::notifyTeamsForNewMarketPlayer($player, $marketEntry);
    }

    /**
     * Builds route URL both in web and console context.
     *
     * @param array<string, scalar> $params
     */
    private static function safeUrl(string $route, array $params = []): string
    {
        if (Yii::$app instanceof \yii\console\Application) {
            $q = http_build_query($params);
            return $q !== '' ? ($route . '?' . $q) : $route;
        }
        return Yii::$app->urlManager->createUrl(array_merge([$route], $params));
    }

    private static function obfuscate(Player $player, int $noise): array
    {
        $fuzz  = fn(int $v): int => max(1, min(99, $v + mt_rand(-$noise, $noise)));
        $exact = $noise <= 5;
        // Round to nearest 5 for medium accuracy, 10 for low
        $round = $noise <= 10 ? 5 : 10;
        $fmt   = fn(int $v): string => $exact
            ? (string) $v
            : '~' . (string) ((int) round($fuzz($v) / $round) * $round);

        return [
            'name'            => $player->name,
            'age'             => $player->age,
            'position'        => $player->position,
            'foot'            => $player->foot,
            'general_skill'   => $fuzz($player->general_skill),
            'natural_overall' => $fuzz($player->getNaturalOverall()),
            'skill_po'        => $fmt($player->skill_po),
            'skill_df'        => $fmt($player->skill_df),
            'skill_cn'        => $fmt($player->skill_cn),
            'skill_pa'        => $fmt($player->skill_pa),
            'skill_rg'        => $fmt($player->skill_rg),
            'skill_cr'        => $fmt($player->skill_cr),
            'skill_tc'        => $fmt($player->skill_tc),
            'skill_tr'        => $fmt($player->skill_tr),
            'potential_score' => $fuzz($player->general_skill),
            'note'            => self::generateNote($player, $noise),
        ];
    }

    /**
     * @param string[] $needs
     * @return array<int, array<string, mixed>>
     */
    private static function buildProspectCandidates(Team $team, array $needs, int $scoutEff, int $limit): array
    {
        $rows = [];
        $position = $needs[0] ?? '';
        /** @var Player[] $players */
        $players = self::prospectQuery((int) $team->id, $position, self::getMinimumOverall((int) $team->id))
            ->limit(max(40, $limit))
            ->all();
        $contexts = self::marketContextForPlayers(array_map(static fn(Player $player): int => (int) $player->id, $players));

        foreach ($players as $player) {
            if (self::isSuppressedProspect((int) $team->id, (int) $player->id)) {
                continue;
            }
            $context = $contexts[(int) $player->id] ?? [
                'source_type' => ScoutingRecommendation::SOURCE_CLUB,
                'source_ref_id' => $player->team_id !== null ? (int) $player->team_id : null,
                'asking_fee' => null,
                'salary_ask' => null,
                'expires_at' => time() + Transfer::listingDays() * 86400,
            ];
            $candidate = self::scoreProspectCandidate(
                $team,
                $player,
                $needs,
                $scoutEff,
                (string) $context['source_type'],
                $context['source_ref_id'] !== null ? (int) $context['source_ref_id'] : null,
                $context['asking_fee'] !== null ? (int) $context['asking_fee'] : null,
                $context['salary_ask'] !== null ? (int) $context['salary_ask'] : null,
                $context['expires_at'] !== null ? (int) $context['expires_at'] : null
            );
            if ($candidate !== null) {
                $rows[] = $candidate;
            }
        }

        usort($rows, static function (array $a, array $b): int {
            $sa = (int) ($a['score'] ?? 0);
            $sb = (int) ($b['score'] ?? 0);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $ca = (int) ($a['confidence'] ?? 0);
            $cb = (int) ($b['confidence'] ?? 0);
            if ($ca !== $cb) {
                return $cb <=> $ca;
            }
            $ea = (int) ($a['expires_at'] ?? 0);
            $eb = (int) ($b['expires_at'] ?? 0);
            if ($ea !== $eb) {
                return $ea <=> $eb;
            }
            return ((int) ($a['player_id'] ?? 0)) <=> ((int) ($b['player_id'] ?? 0));
        });

        return $rows;
    }

    /**
     * @param int[] $playerIds
     * @return array<int, array{source_type:string,source_ref_id:?int,asking_fee:?int,salary_ask:?int,expires_at:?int}>
     */
    public static function marketContextForPlayers(array $playerIds): array
    {
        $playerIds = array_values(array_unique(array_filter(array_map('intval', $playerIds))));
        if ($playerIds === []) {
            return [];
        }

        $contexts = [];
        $poolEntries = PlayerPool::find()
            ->where(['player_id' => $playerIds])
            ->andWhere(['>', 'expires_at', time()])
            ->orderBy(['expires_at' => SORT_ASC])
            ->all();
        foreach ($poolEntries as $entry) {
            $contexts[(int) $entry->player_id] = [
                'source_type' => ScoutingRecommendation::SOURCE_POOL,
                'source_ref_id' => (int) $entry->id,
                'asking_fee' => (int) $entry->asking_fee,
                'salary_ask' => (int) $entry->salary_ask,
                'expires_at' => (int) $entry->expires_at,
            ];
        }

        $transfers = Transfer::find()
            ->where(['player_id' => $playerIds])
            ->andWhere(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->orderBy(['expires_at' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        foreach ($transfers as $transfer) {
            $salaryAsk = (int) $transfer->proposed_salary;
            $contexts[(int) $transfer->player_id] = [
                'source_type' => ScoutingRecommendation::SOURCE_LISTED,
                'source_ref_id' => (int) $transfer->id,
                'asking_fee' => (int) ($transfer->asking_fee ?: $transfer->fee),
                'salary_ask' => $salaryAsk > 0 ? $salaryAsk : null,
                'expires_at' => $transfer->expires_at !== null
                    ? (int) $transfer->expires_at
                    : time() + Transfer::listingDays() * 86400,
            ];
        }

        return $contexts;
    }

    /**
     * @param string[] $needs
     * @return array<string, mixed>|null
     */
    private static function scoreProspectCandidate(
        Team $team,
        Player $player,
        array $needs,
        int $scoutEff,
        string $sourceType,
        ?int $sourceRefId,
        ?int $askingFee,
        ?int $salaryAsk,
        ?int $expiresAt
    ): ?array {
        $position = strtoupper((string) $player->position);
        if (!in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            return null;
        }

        if (ScoutingAlert::find()->where(['team_id' => (int) $team->id, 'player_id' => (int) $player->id])->exists()) {
            return null;
        }
        if (ScoutingReport::find()->where([
            'team_id' => (int) $team->id,
            'player_id' => (int) $player->id,
            'status' => ['pending', 'ready'],
        ])->exists()) {
            return null;
        }

        $general = (int) $player->general_skill;
        $overall = (int) round($player->getNaturalOverall());
        $potential = max($general, (int) $player->potential);
        $gap = max(0, $potential - $general);
        $readiness = (int) round(((int) $player->form + (int) $player->freshness + (int) $player->condition) / 3);
        $age = (int) $player->age;
        $needMatch = in_array($position, $needs, true);
        $budget = max(1, (int) $team->budget);

        $ageBonus = match (true) {
            $age <= 18 => 14,
            $age <= 20 => 12,
            $age <= 23 => 9,
            $age <= 26 => 6,
            $age <= 29 => 3,
            default => 0,
        };
        $needBonus = $needMatch ? 14 : (empty($needs) ? 8 : -5);
        $potentialBonus = min(22, (int) round($gap * 0.9));
        $readinessBonus = (int) round(($readiness - 50) * 0.2);
        $overallBonus = (int) round($overall * 0.42);
        $skillBonus = (int) round($general * 0.16);

        $affordabilityPenalty = 0;
        $feeRatio = null;
        if ($askingFee !== null && $askingFee > 0) {
            $feeRatio = round($askingFee / $budget, 2);
            if ($feeRatio > 1.00) {
                $affordabilityPenalty -= 24;
            } elseif ($feeRatio > 0.80) {
                $affordabilityPenalty -= 14;
            } elseif ($feeRatio > 0.60) {
                $affordabilityPenalty -= 8;
            } elseif ($feeRatio > 0.40) {
                $affordabilityPenalty -= 3;
            }
        }

        $salaryPenalty = 0;
        if ($salaryAsk !== null && $salaryAsk > 0) {
            $salaryRatio = $salaryAsk / max(1, $budget);
            if ($salaryRatio > 0.20) {
                $salaryPenalty -= 10;
            } elseif ($salaryRatio > 0.10) {
                $salaryPenalty -= 5;
            }
        }

        $sourceBonus = $sourceType === ScoutingRecommendation::SOURCE_POOL ? 4 : 0;
        $score = max(0, min(100, (int) round(
            $overallBonus
            + $skillBonus
            + $potentialBonus
            + $ageBonus
            + $needBonus
            + $readinessBonus
            + $sourceBonus
            + $affordabilityPenalty
            + $salaryPenalty
        )));

        $confidence = max(20, min(95, (int) round(
            35
            + ($scoutEff * 0.45)
            + min(18, $gap * 0.6)
            + min(10, max(-10, $readiness - 50) * 0.3)
            - ($feeRatio !== null && $feeRatio > 0.9 ? 4 : 0)
        )));

        $strengths = [];
        $weaknesses = [];
        if ($age <= 23) {
            $strengths[] = Yii::t('app', 'Young profile');
        }
        if ($gap >= 15) {
            $strengths[] = Yii::t('app', 'High growth margin');
        }
        if ($readiness >= 65) {
            $strengths[] = Yii::t('app', 'Good current condition');
        }
        if ($overall >= 60) {
            $strengths[] = Yii::t('app', 'Ready for an immediate rotation role');
        }

        if ($age >= 29) {
            $weaknesses[] = Yii::t('app', 'Limited long-term upside');
        }
        if ($readiness < 50) {
            $weaknesses[] = Yii::t('app', 'Current physical status is not ideal');
        }
        if ($feeRatio !== null && $feeRatio > 0.8) {
            $weaknesses[] = Yii::t('app', 'Price is heavy for current budget');
        }
        if ($salaryAsk !== null && $salaryAsk > 0 && $salaryAsk / $budget > 0.1) {
            $weaknesses[] = Yii::t('app', 'Wage demand is above average');
        }

        $roleLabel = match ($position) {
            'GK' => Yii::t('app', 'Goalkeeper'),
            'DF' => Yii::t('app', 'Defender'),
            'MF' => Yii::t('app', 'Midfielder'),
            'FW' => Yii::t('app', 'Forward'),
            default => Yii::t('app', 'Player'),
        };

        $summaryParts = [];
        if ($needMatch) {
            $summaryParts[] = Yii::t('app', 'fits one of your requested roles');
        }
        if ($gap >= 15) {
            $summaryParts[] = Yii::t('app', 'has strong growth upside');
        } elseif ($overall >= 65) {
            $summaryParts[] = Yii::t('app', 'is already close to ready');
        } else {
            $summaryParts[] = Yii::t('app', 'can still develop');
        }
        if ($readiness >= 65) {
            $summaryParts[] = Yii::t('app', 'with solid current condition');
        }

        $reasonText = $roleLabel . ' ' . implode(', ', $summaryParts) . '.';
        $reasonText = trim(preg_replace('/\s+/', ' ', $reasonText));
        if ($reasonText === '.') {
            $reasonText = Yii::t('app', 'Interesting profile for your shortlist.');
        }

        return [
            'player_id' => (int) $player->id,
            'source_type' => $sourceType,
            'source_ref_id' => $sourceRefId,
            'asking_fee' => $askingFee,
            'salary_ask' => $salaryAsk,
            'expires_at' => $expiresAt,
            'score' => $score,
            'confidence' => $confidence,
            'reason_text' => $reasonText,
            'reason_json' => [
                'strengths' => array_values(array_unique($strengths)),
                'weaknesses' => array_values(array_unique($weaknesses)),
                'need_match' => $needMatch,
                'readiness' => $readiness,
                'potential_gap' => $gap,
                'natural_overall' => $overall,
                'general_skill' => $general,
                'fee_ratio' => $feeRatio,
            ],
        ];
    }

    private static function isSuppressedProspect(int $teamId, int $playerId): bool
    {
        $cutoff = time() - self::PROSPECT_SUPPRESSION_SECONDS;
        return ScoutingRecommendation::find()
            ->where([
                'team_id' => $teamId,
                'player_id' => $playerId,
                'status' => [ScoutingRecommendation::STATUS_ARCHIVED, ScoutingRecommendation::STATUS_DISMISSED, ScoutingRecommendation::STATUS_SCOUTED, ScoutingRecommendation::STATUS_EXPIRED],
            ])
            ->andWhere(['>', 'updated_at', $cutoff])
            ->exists();
    }

    private static function buildReportConfidence(Player $player, int $scoutEff, int $noise): int
    {
        $base = 48 + (int) round($scoutEff * 0.35);
        $base += (int) min(10, max(0, (int) $player->experience / 12));
        $base -= (int) round($noise * 0.6);
        return (int) max(25, min(95, $base));
    }

    /**
     * @return string[]
     */
    private static function buildStrengths(Player $player): array
    {
        $strengths = [];
        if ((int) $player->general_skill >= 75) {
            $strengths[] = Yii::t('app', 'High current skill level');
        }
        if ((int) $player->potential > (int) $player->general_skill) {
            $strengths[] = Yii::t('app', 'Room to improve');
        }
        if ((int) $player->form >= 65) {
            $strengths[] = Yii::t('app', 'Strong form');
        }
        if ((int) $player->freshness >= 65) {
            $strengths[] = Yii::t('app', 'Fresh enough to play soon');
        }
        if ((int) $player->experience >= 60) {
            $strengths[] = Yii::t('app', 'Useful experience');
        }
        return array_values(array_unique($strengths));
    }

    /**
     * @return string[]
     */
    private static function buildWeaknesses(Player $player): array
    {
        $weaknesses = [];
        if ((int) $player->age >= 30) {
            $weaknesses[] = Yii::t('app', 'Limited long-term upside');
        }
        if ((int) $player->freshness < 45) {
            $weaknesses[] = Yii::t('app', 'Needs recovery');
        }
        if ((int) $player->condition < 45) {
            $weaknesses[] = Yii::t('app', 'Condition is not optimal');
        }
        if ((int) $player->general_skill < 50) {
            $weaknesses[] = Yii::t('app', 'Still raw');
        }
        return array_values(array_unique($weaknesses));
    }

    private static function buildFitNote(Player $player): string
    {
        return match (strtoupper((string) $player->position)) {
            'GK' => Yii::t('app', 'Natural fit for the last line'),
            'DF' => Yii::t('app', 'Useful in a compact back line'),
            'MF' => Yii::t('app', 'Good for balance and ball circulation'),
            'FW' => Yii::t('app', 'Can add threat in the final third'),
            default => Yii::t('app', 'Interesting tactical profile'),
        };
    }

    public static function scoutDetailTier(int $efficiency): int
    {
        if ($efficiency <= 0) {
            return 0;
        }
        if ($efficiency < 35) {
            return 1;
        }
        if ($efficiency < 60) {
            return 2;
        }
        if ($efficiency < 80) {
            return 3;
        }
        return 4;
    }

    public static function aiCandidateLimitForTier(int $tier): int
    {
        return match (max(0, min(4, $tier))) {
            0 => 0,
            1 => 1,
            2 => 2,
            3 => 3,
            default => 5,
        };
    }

    /**
     * @return array{player:Player, score:int, reason:string}|null
     */
    public static function selectGrowthCandidate(int $teamId): ?array
    {
        $players = Player::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['<=', 'age', 28])
            ->andWhere(['is', 'injury_weeks', null])
            ->all();

        if (empty($players)) {
            $players = Player::find()->where(['team_id' => $teamId])->all();
        }
        if (empty($players)) {
            return null;
        }

        $best = null;
        $bestScore = -1;
        foreach ($players as $player) {
            $potentialGap = max(0, (int) $player->potential - (int) $player->general_skill);
            $ageBonus = max(0, 30 - (int) $player->age) * 3;
            $readiness = (int) round(((int) $player->form + (int) $player->freshness + (int) $player->condition) / 3);
            $score = $potentialGap * 2 + $ageBonus + (int) round($readiness * 0.1);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $player;
            }
        }

        if (!$best) {
            return null;
        }

        $reason = Yii::t('app', 'Highest growth potential in the squad: age {age}, potential gap +{gap}', [
            'age' => $best->age,
            'gap' => max(0, (int) $best->potential - (int) $best->general_skill),
        ]);

        return ['player' => $best, 'score' => $bestScore, 'reason' => $reason];
    }

    /**
     * Queue a growth scout report for the best candidate in the roster.
     */
    public static function queueGrowthScout(int $teamId): ?ScoutingReport
    {
        if (!self::canScout($teamId)) {
            return null;
        }

        $candidate = self::selectGrowthCandidate($teamId);
        if (!$candidate) {
            return null;
        }

        $existing = ScoutingReport::find()
            ->where(['team_id' => $teamId, 'player_id' => $candidate['player']->id, 'status' => self::STATUS_PENDING_GROWTH])
            ->one();
        if ($existing) {
            return $existing;
        }

        $eff = self::getScoutEfficiency($teamId);
        // SIP-0210 #2: growth scout takes at most 8h; efficiency shortens it (4h→1h).
        $hours = max(1, (int) ceil(4 - $eff / 33));

        $report = new ScoutingReport();
        $report->team_id = $teamId;
        $report->player_id = (int) $candidate['player']->id;
        $report->status = 'pending';
        $report->scout_eff = $eff;
        $report->ready_at = time() + min($hours * 3600, self::SCOUT_MAX_SECONDS);
        $report->report_text = json_encode([
            'growth_scout' => true,
            'selection_score' => $candidate['score'],
            'selection_reason' => $candidate['reason'],
        ], JSON_UNESCAPED_UNICODE);
        $report->save(false);

        return $report;
    }

    /**
     * Build tier-appropriate context for growth AI analysis.
     *
     * @return array<string, mixed>
     */
    public static function buildGrowthContext(Player $player, Team $team, int $tier): array
    {
        $ctx = [
            'player_id' => (int) $player->id,
            'name' => (string) $player->name,
            'position' => strtoupper((string) $player->position),
            'age' => (int) $player->age,
            'general_skill' => (int) $player->general_skill,
        ];

        if ($tier >= 1) {
            $ctx['potential_gap'] = max(0, (int) $player->potential - (int) $player->general_skill);
            $ctx['form'] = (int) $player->form;
            $ctx['freshness'] = (int) $player->freshness;
            $ctx['condition'] = (int) $player->condition;
            $ctx['natural_overall'] = (int) round($player->getNaturalOverall());
        }

        if ($tier >= 2) {
            $ctx['skills'] = [
                'po' => (int) $player->skill_po,
                'df' => (int) $player->skill_df,
                'cn' => (int) $player->skill_cn,
                'pa' => (int) $player->skill_pa,
                'rg' => (int) $player->skill_rg,
                'cr' => (int) $player->skill_cr,
                'tc' => (int) $player->skill_tc,
                'tr' => (int) $player->skill_tr,
            ];
            $ctx['experience'] = (int) $player->experience;
            $ctx['morale'] = (int) $player->morale;
        }

        if ($tier >= 3) {
            $ctx['character'] = (string) $player->character;
            $talents = [];
            for ($i = 1; $i <= 2; $i++) {
                $name = $player->{'talent' . $i . '_name'} ?? null;
                $level = (int) ($player->{'talent' . $i . '_level'} ?? 0);
                if ($name && $level > 0) {
                    $talents[] = ['name' => $name, 'level' => $level];
                }
            }
            $ctx['talents'] = $talents;
            $ctx['team_name'] = (string) $team->name;
        }

        if ($tier >= 4) {
            $roster = Player::find()->where(['team_id' => $team->id])->all();
            $rosterSummary = [];
            foreach ($roster as $p) {
                if ((int) $p->id === (int) $player->id) {
                    continue;
                }
                $rosterSummary[] = [
                    'name' => $p->name,
                    'position' => $p->position,
                    'age' => (int) $p->age,
                    'ovr' => (int) round($p->getNaturalOverall()),
                ];
            }
            $ctx['roster'] = $rosterSummary;
            $ctx['budget'] = (int) $team->budget;
        }

        return $ctx;
    }

    private const STATUS_PENDING_GROWTH = 'pending';

    private static function generateNote(Player $player, int $noise): string
    {
        $adj = match (true) {
            $player->general_skill >= 75 => 'eccellente',
            $player->general_skill >= 60 => 'buono',
            $player->general_skill >= 45 => 'discreto',
            default                       => 'modesto',
        };

        if ($noise > 20) {
            return "Giocatore {$adj} per la categoria. Difficile valutare con precisione.";
        }

        $charNote = $player->character ? ' ' . ucfirst($player->character) . '.' : '';
        return "Giocatore {$adj}.{$charNote} Valutazione attendibile.";
    }
}
