<?php

declare(strict_types=1);

namespace app\components;

use app\components\NewsService;
use app\components\NotificationService;
use app\components\PlayerAttributeHelper;
use app\components\seeders\PlayerSeeder;
use app\models\AcademyScoutRequest;
use app\models\Contract;
use app\models\NewsItem;
use app\models\Player;
use app\models\Team;
use Yii;

/**
 * SIP-0103: Youth Academy business logic.
 *
 * - generateYouth(): seed youth players for a team
 * - developPlayers(): weekly growth tick for all youth players
 * - promotePlayer(): move a youth player to the first team
 */
final class YouthAcademyService
{
    private const YOUTH_AGES       = [15, 16, 17, 18];
    private const MAX_YOUTH_SQUAD  = 18;
    private const POSITIONS        = ['GK', 'DF', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'WG', 'WG', 'FW', 'FW'];

    /** SIP-0233: minimum youth roster so a valid XI (1 GK + 1 per role) is always fieldable. */
    public const YOUTH_ROSTER_FLOOR = 11;
    public const RECRUITMENT_POOL_SIZE = 8;
    private const YOUTH_ROLES       = ['GK', 'DF', 'MF', 'WG', 'FW'];

    // SIP-0294: PROMOTION_MIN_OVR is no longer a server-side gate (promotion is always allowed,
    // see promotePlayer() below) — it is now only the UI "low OVR" warning threshold. Lowered
    // from 50 to 40: production data showed 99.97% of youth were below 50 (median ~34.5,
    // growing ~0.4-0.5/week), making the old hard gate effectively unusable.
    // PROMOTION_SKILL_THRESHOLD stays as the separate "ready/recommended" cosmetic hint.
    public const PROMOTION_MIN_OVR = 40;
    public const PROMOTION_SKILL_THRESHOLD = 65;

    // SIP-0229/SIP-0294: youth growth is tunable via these constants. Raised further in
    // SIP-0294 (was 1.05/3) so promotion is reachable in a reasonable number of weeks now
    // that it is no longer gated — roughly 2.5x the prior general_skill growth rate.
    private const GROWTH_MULT           = 1.8; // base growth multiplier
    private const GROWTH_RANDOM_MAX     = 5;   // random_int(0, N) per stat/week
    private const POTENTIAL_CAP_PCT     = 0.90; // a stat can grow up to this fraction of potential in the academy
    private const PRIMARY_WEIGHT        = 1.0;
    private const SECONDARY_WEIGHT      = 0.5;
    private const OFFROLE_WEIGHT        = 0.20; // was 0.15 → off-role skills develop a bit more
    private const AGE_GROWTH_BONUS_PER_YEAR = 0.10; // each year below the pivot speeds growth
    private const AGE_GROWTH_PIVOT      = 18;   // no age bonus at/after 18
    private const AGE_GROWTH_CAP        = 0.40; // max age bonus

    /**
     * SIP-0229: age curve — younger prospects grow faster, tapering to 1.0 at the pivot age.
     */
    public static function youthAgeGrowthFactor(int $age): float
    {
        $bonus = (self::AGE_GROWTH_PIVOT - $age) * self::AGE_GROWTH_BONUS_PER_YEAR;
        if ($bonus < 0) {
            $bonus = 0.0;
        }
        if ($bonus > self::AGE_GROWTH_CAP) {
            $bonus = self::AGE_GROWTH_CAP;
        }
        return 1.0 + $bonus;
    }

    // Skill stats that grow during development
    private const GROW_STATS = [
        'skill_po', 'skill_df', 'skill_cn', 'skill_pa',
        'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr',
    ];

    /**
     * Seed `$count` youth players for `$teamId` if they don't have enough.
     * Returns number of players created.
     */
    public static function generateYouth(int $teamId, int $count = 5): int
    {
        $existing = Player::find()
            ->where(['team_id' => $teamId, 'is_youth' => 1])
            ->count();

        $toCreate = max(0, min($count, self::MAX_YOUTH_SQUAD - $existing));
        if ($toCreate <= 0) {
            return 0;
        }

        $seeder  = new PlayerSeeder();
        $created = 0;
        $numbers = self::nextYouthNumbers($teamId);
        $positions = self::positionsToCreate($teamId, $toCreate);

        for ($i = 0; $i < $toCreate; $i++) {
            $candidate = self::buildYouthCandidate($seeder, $numbers[$i] ?? 0, $positions[$i] ?? '');
            $player = self::instantiateYouthCandidate($teamId, $candidate);

            if ($player->save(false)) {
                PlayerAttributeHelper::ensureInitialTalents($player);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Weekly development tick: improve youth players based on their growth_rate.
     * Returns total players developed across all teams.
     */
    private const ROLE_PRIMARY_STATS = [
        'GK' => ['skill_po'],
        'DF' => ['skill_df', 'skill_cn'],
        'MF' => ['skill_cn', 'skill_pa', 'skill_rg'],
        'WG' => ['skill_cr', 'skill_tc', 'skill_tr', 'skill_pa'],
        'FW' => ['skill_tr', 'skill_tc', 'skill_cr'],
    ];

    private const ROLE_SECONDARY_STATS = [
        'GK' => ['skill_rg', 'skill_tc'],
        'DF' => ['skill_pa', 'skill_tc'],
        'MF' => ['skill_tc', 'skill_cr'],
        'WG' => ['skill_rg'],
        'FW' => ['skill_pa', 'skill_rg'],
    ];

    public static function developPlayers(): int
    {
        $youths = Player::find()->where(['is_youth' => 1])->all();
        $count  = 0;
        $seniorTrainingByTeam = [];

        foreach ($youths as $player) {
            /** @var Player $player */
            $growthRate = (float) $player->growth_rate * self::GROWTH_MULT * self::youthAgeGrowthFactor((int) $player->age);
            $youthCoach = \app\models\Staff::findOne(['team_id' => $player->team_id, 'role' => \app\models\Staff::ROLE_YOUTH_COACH]);
            if ($youthCoach) {
                $growthRate *= 1.0 + ((int) $youthCoach->efficiency) * 0.005;
            }
            $potential  = (int) $player->potential;
            $current    = (int) $player->general_skill;

            if ($current >= $potential) {
                $player->save(false);
                continue;
            }

            $teamId = (int) $player->team_id;
            if (!isset($seniorTrainingByTeam[$teamId])) {
                $seniorTrainingByTeam[$teamId] = self::loadSeniorTrainingAllocs($teamId);
            }
            $seniorAllocs = $seniorTrainingByTeam[$teamId];

            $position = strtoupper((string) $player->position);
            $primary = self::ROLE_PRIMARY_STATS[$position] ?? [];
            $secondary = self::ROLE_SECONDARY_STATS[$position] ?? [];

            $improved = false;
            foreach (self::GROW_STATS as $stat) {
                $val = (int) $player->$stat;
                $cap = (int) round($potential * self::POTENTIAL_CAP_PCT);
                if ($val >= $cap) {
                    continue;
                }

                $roleWeight = in_array($stat, $primary, true) ? self::PRIMARY_WEIGHT
                    : (in_array($stat, $secondary, true) ? self::SECONDARY_WEIGHT : self::OFFROLE_WEIGHT);

                $seniorAlloc = (int) ($seniorAllocs[$stat] ?? 10);
                $effectiveAlloc = (int) round(($roleWeight * 70 * 0.70) + ($seniorAlloc * 0.30));
                $intensity = max(0.1, $effectiveAlloc / 100.0);

                $boost = (int) round(random_int(0, self::GROWTH_RANDOM_MAX) * $growthRate * $intensity);
                if ($boost > 0) {
                    $player->$stat = min($cap, $val + $boost);
                    $improved = true;
                }
            }

            if ($improved) {
                $allStats = ['skill_po','skill_df','skill_cn','skill_pa','skill_rg','skill_cr','skill_tc','skill_tr'];
                $player->general_skill = (int) round(
                    array_sum(array_map(fn($k) => (int) $player->$k, $allStats)) / 8
                );
            }

            $player->save(false);
            $count++;
        }

        return $count;
    }

    private static function loadSeniorTrainingAllocs(int $teamId): array
    {
        $row = \Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_player}} WHERE team_id = :t LIMIT 1',
            [':t' => $teamId]
        )->queryOne();

        if (!$row) {
            return [];
        }

        $map = [];
        $allocToStat = [
            'alloc_po' => 'skill_po', 'alloc_df' => 'skill_df', 'alloc_cn' => 'skill_cn',
            'alloc_pa' => 'skill_pa', 'alloc_rg' => 'skill_rg', 'alloc_cr' => 'skill_cr',
            'alloc_tc' => 'skill_tc', 'alloc_tr' => 'skill_tr',
        ];
        foreach ($allocToStat as $allocKey => $statKey) {
            $map[$statKey] = (int) ($row[$allocKey] ?? 10);
        }
        return $map;
    }

    /**
     * Ensure a human team's academy has at least $target youth players.
     */
    /**
     * SIP-0233: guarantee a fieldable youth roster — at least YOUTH_ROSTER_FLOOR players with
     * at least one per role (GK, DF, MF, WG, FW). Used by the CPU maintenance cycle so CPU
     * clubs (never reached by the human-only seeding) can always field a youth XI.
     *
     * Generates only what is missing: first one player for each uncovered role (GK first),
     * then tops up to the floor. Capped at MAX_YOUTH_SQUAD. Idempotent. Returns players created.
     */
    public static function ensureRosterFloor(int $teamId): int
    {
        $have = array_fill_keys(self::YOUTH_ROLES, 0);
        $rows = Player::find()
            ->select(['position', 'COUNT(*) AS c'])
            ->where(['team_id' => $teamId, 'is_youth' => 1])
            ->groupBy(['position'])
            ->asArray()
            ->all();
        foreach ($rows as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            if (array_key_exists($pos, $have)) {
                $have[$pos] = (int) ($row['c'] ?? 0);
            }
        }
        $total = array_sum($have);
        $created = 0;

        // 1) One player for each uncovered role (GK first), so a valid XI is composable.
        $missing = [];
        foreach (self::YOUTH_ROLES as $role) {
            if ($have[$role] === 0) {
                $missing[] = $role;
            }
        }
        if ($missing !== [] && $total < self::MAX_YOUTH_SQUAD) {
            $missing = array_slice($missing, 0, self::MAX_YOUTH_SQUAD - $total);
            $created += self::generateYouthPositions($teamId, $missing);
            $total += count($missing);
        }

        // 2) Top up to the floor with role-preference generation.
        if ($total < self::YOUTH_ROSTER_FLOOR) {
            $created += self::generateYouth(
                $teamId,
                min(self::YOUTH_ROSTER_FLOOR - $total, self::MAX_YOUTH_SQUAD - $total)
            );
        }

        return $created;
    }

    /**
     * Generate youth players at explicit positions (one per entry). Used by ensureRosterFloor
     * to fill specific uncovered roles.
     *
     * @param string[] $positions
     */
    private static function generateYouthPositions(int $teamId, array $positions): int
    {
        if ($positions === []) {
            return 0;
        }

        $seeder  = new PlayerSeeder();
        $numbers = self::nextYouthNumbers($teamId);
        $created = 0;
        $i = 0;
        foreach ($positions as $position) {
            $candidate = self::buildYouthCandidate($seeder, $numbers[$i] ?? 0, $position);
            $player = self::instantiateYouthCandidate($teamId, $candidate);
            if ($player->save(false)) {
                PlayerAttributeHelper::ensureInitialTalents($player);
                $created++;
            }
            $i++;
        }

        return $created;
    }

    public static function ensureSeeded(int $teamId, int $target = 8): int
    {
        $existing = (int) Player::find()
            ->where(['team_id' => $teamId, 'is_youth' => 1])
            ->count();

        if ($existing >= $target) {
            return 0;
        }

        return self::generateYouth($teamId, $target - $existing);
    }

    /**
     * Create a pending youth scouting request.
     */
    public static function requestRecruitment(int $teamId, int $userId, int $budgetSpent, string $position = ''): AcademyScoutRequest
    {
        $now = time();
        $request = new AcademyScoutRequest();
        $request->team_id = $teamId;
        $request->user_id = $userId;
        $request->status = AcademyScoutRequest::STATUS_PENDING;
        $request->budget_spent = max(0, $budgetSpent);
        // SIP-0210 #2: youth scouting capped at 8 hours.
        $request->ready_at = $now + \app\components\ScoutingService::SCOUT_MAX_SECONDS;
        $request->created_at = $now;
        $request->updated_at = $now;
        if ($position !== '' && in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $request->candidates_json = json_encode(['requested_position' => $position]);
        }
        $request->save(false);

        return $request;
    }

    /**
     * Build three youth prospects for recruitment.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * SIP-0235: mature a PENDING scout request to READY (build candidates + notify). Idempotent
     * — acts only on PENDING. Shared by AcademyScoutJob and the overdue reconciliation, so a lost
     * delayed job can no longer orphan a request forever. Returns true if it matured the request.
     */
    public static function fulfillScoutRequest(AcademyScoutRequest $request): bool
    {
        if ((string) $request->status !== AcademyScoutRequest::STATUS_PENDING) {
            return false;
        }

        $request->ready_at = $request->ready_at ?: time();
        $request->status = AcademyScoutRequest::STATUS_READY;
        $request->expires_at = $request->ready_at + AcademyScoutRequest::READY_TTL_SECONDS;
        $request->completed_at = time();

        $meta = json_decode((string) $request->candidates_json, true);
        $requestedPosition = is_array($meta) ? (string) ($meta['requested_position'] ?? '') : '';
        $request->candidates_json = json_encode(
            self::buildRecruitmentCandidates((int) $request->team_id, (int) $request->budget_spent, $requestedPosition),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $request->error = null;
        $request->save(false, ['status', 'ready_at', 'expires_at', 'completed_at', 'candidates_json', 'error', 'updated_at']);

        $userId = (int) $request->user_id;
        if ($userId > 0) {
            [$title, $body] = UserLanguage::run($userId, static fn (): array => [
                Yii::t('app', 'Youth scouting report ready'),
                Yii::t('app', 'Open the academy page to review the young talents.'),
            ]);
            NotificationService::notify(
                $userId,
                NewsItem::CAT_SYSTEM,
                '🎓',
                $title,
                $body,
                '/academy/index',
                1,
                "🎓 <b>" . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body)
            );
        }

        return true;
    }

    /**
     * SIP-0235: mature any PENDING scout request whose ready_at has passed, even if its delayed
     * job was lost (e.g. a Redis restart before persistence). Optionally scoped to one team.
     * Returns the number of requests matured.
     */
    public static function reconcileOverdueScoutRequests(?int $teamId = null, ?int $now = null): int
    {
        $now ??= time();
        $query = AcademyScoutRequest::find()
            ->where(['status' => AcademyScoutRequest::STATUS_PENDING])
            ->andWhere(['>', 'ready_at', 0])
            ->andWhere(['<=', 'ready_at', $now]);
        if ($teamId !== null) {
            $query->andWhere(['team_id' => $teamId]);
        }

        $matured = 0;
        foreach ($query->all() as $request) {
            if (self::fulfillScoutRequest($request)) {
                $matured++;
            }
        }

        return $matured;
    }

    public static function buildRecruitmentCandidates(int $teamId, int $budgetSpent, string $requestedPosition = ''): array
    {
        $seeder = new PlayerSeeder();
        $count = self::RECRUITMENT_POOL_SIZE;
        $out = [];
        $numbers = self::nextYouthNumbers($teamId);

        for ($i = 0; $i < $count; $i++) {
            $candidate = self::buildYouthCandidate($seeder, $numbers[$i] ?? 0, $requestedPosition);
            $candidate['natural_overall'] = self::candidateNaturalOverall($candidate);
            $candidate['cost'] = self::candidateCost($candidate, $budgetSpent, $i);
            $candidate['bought'] = false;
            $out[] = $candidate;
        }

        return $out;
    }

    /**
     * Canonical natural-role OVR for a generated candidate that is not a Player row yet.
     *
     * @param array<string,mixed> $candidate
     */
    public static function candidateNaturalOverall(array $candidate): int
    {
        $player = new Player();
        $player->setAttributes($candidate, false);
        $player->position = strtoupper((string) ($candidate['position'] ?? 'MF'));
        $player->foot = (string) ($candidate['foot'] ?? 'LR');
        return $player->getNaturalOverall();
    }

    /**
     * Keep original JSON indexes: sign/dismiss actions address candidates by request + index.
     *
     * @param array<int|string,mixed> $candidates
     * @return array<int,array<string,mixed>>
     */
    public static function filterRecruitmentCandidates(
        array $candidates,
        string $position = '',
        int $minOverall = 0,
        int $minPotential = 0,
        bool $availableOnly = true
    ): array {
        $position = strtoupper(trim($position));
        if (!in_array($position, self::YOUTH_ROLES, true)) {
            $position = '';
        }
        $minOverall = max(0, min(99, $minOverall));
        $minPotential = max(0, min(99, $minPotential));
        $filtered = [];

        foreach ($candidates as $index => $candidate) {
            if (!is_array($candidate) || !is_numeric($index)) {
                continue;
            }
            if ($availableOnly && (!empty($candidate['bought']) || !empty($candidate['dismissed']))) {
                continue;
            }

            $candidate['natural_overall'] = (int) ($candidate['natural_overall'] ?? self::candidateNaturalOverall($candidate));
            if ($position !== '' && strtoupper((string) ($candidate['position'] ?? '')) !== $position) {
                continue;
            }
            if ((int) $candidate['natural_overall'] < $minOverall || (int) ($candidate['potential'] ?? 0) < $minPotential) {
                continue;
            }
            $filtered[(int) $index] = $candidate;
        }

        return $filtered;
    }

    /** @param array<int|string,mixed> $candidates */
    public static function allRecruitmentCandidatesResolved(array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if (!is_array($candidate) || (empty($candidate['bought']) && empty($candidate['dismissed']))) {
                return false;
            }
        }
        return true;
    }

    public static function queueYouthAiRankingJob(
        int $teamId,
        string $position = '',
        int $minOverall = 0,
        int $minPotential = 0
    ): bool {
        if (!ScoutingService::canScout($teamId)) {
            return false;
        }

        $job = new \app\jobs\RankYouthScoutingCandidatesJob([
            'teamId' => $teamId,
            'position' => $position,
            'minOverall' => $minOverall,
            'minPotential' => $minPotential,
        ]);
        if (Yii::$app->has('queue')) {
            $queue = Yii::$app->get('queue');
            if ($queue instanceof \yii\queue\Queue) {
                $queue->push($job);
                return true;
            }
        }

        return self::rankRecruitmentCandidatesForTeam($teamId, $position, $minOverall, $minPotential) > 0;
    }

    public static function rankRecruitmentCandidatesForTeam(
        int $teamId,
        string $position = '',
        int $minOverall = 0,
        int $minPotential = 0
    ): int {
        $team = Team::findOne($teamId);
        if (!$team || !ScoutingService::canScout($teamId)) {
            return 0;
        }

        $requests = AcademyScoutRequest::find()
            ->where(['team_id' => $teamId, 'status' => AcademyScoutRequest::STATUS_READY])
            ->andWhere(['>', 'expires_at', time()])
            ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
            ->all();
        $references = [];
        $requestCandidates = [];
        $payloadCandidates = [];
        $efficiency = ScoutingService::getScoutEfficiency($teamId);
        $language = self::teamLanguage($team);

        foreach ($requests as $request) {
            $all = json_decode((string) $request->candidates_json, true);
            if (!is_array($all)) {
                continue;
            }
            foreach ($all as &$candidate) {
                if (!is_array($candidate)) {
                    continue;
                }
                foreach (['ai_rank', 'ai_score', 'ai_reason', 'ai_pros', 'ai_cons', 'ai_model', 'ai_ranked_at'] as $field) {
                    unset($candidate[$field]);
                }
            }
            unset($candidate);
            $requestCandidates[(int) $request->id] = $all;

            foreach (self::filterRecruitmentCandidates($all, $position, $minOverall, $minPotential) as $index => $candidate) {
                $rankingId = self::candidateRankingId((int) $request->id, $index);
                $overall = (int) $candidate['natural_overall'];
                $general = (int) ($candidate['general_skill'] ?? $overall);
                $potential = (int) ($candidate['potential'] ?? $general);
                $gap = max(0, $potential - $general);
                $score = max(0, min(100, (int) round(
                    ($overall * 0.35)
                    + ($potential * 0.35)
                    + ($gap * 0.45)
                    + ((float) ($candidate['growth_rate'] ?? 1.0) * 8)
                )));
                $growthRate = (float) ($candidate['growth_rate'] ?? 1.0);
                $references[$rankingId] = ['request_id' => (int) $request->id, 'index' => $index];
                $payloadCandidates[] = [
                    'player_id' => $rankingId,
                    'name' => (string) ($candidate['name'] ?? ''),
                    'position' => strtoupper((string) ($candidate['position'] ?? '')),
                    'age' => (int) ($candidate['age'] ?? 0),
                    'natural_overall' => $overall,
                    'general_skill' => $general,
                    'potential' => $potential,
                    'potential_gap' => $gap,
                    'growth_rate' => $growthRate,
                    'readiness' => 100,
                    'score' => $score,
                    'confidence' => max(20, min(95, 35 + (int) round($efficiency * 0.6))),
                    'asking_fee' => (int) ($candidate['cost'] ?? 0),
                    'salary_ask' => null,
                    'source_type' => 'academy_pool',
                    'reason_text' => Yii::t('app', 'Potential {potential}, OVR {overall}, growth {growth}x.', [
                        'potential' => $potential,
                        'overall' => $overall,
                        'growth' => FormatHelper::dec($growthRate, 2),
                    ], $language),
                    'strengths' => [
                        Yii::t('app', 'Potential {value}', ['value' => $potential], $language),
                        Yii::t('app', 'Growth rate {value}x', ['value' => FormatHelper::dec($growthRate, 2)], $language),
                    ],
                    'weaknesses' => $overall < 45
                        ? [Yii::t('app', 'Needs time before first-team football', [], $language)]
                        : [],
                ];
            }
        }

        if ($payloadCandidates === []) {
            return 0;
        }

        $tier = ScoutingService::scoutDetailTier($efficiency);
        $desired = ScoutingService::aiCandidateLimitForTier($tier);
        if ($desired <= 0) {
            return 0;
        }
        $result = ScoutingAiService::rankProspects([
            'scope' => 'youth',
            'team' => ['id' => (int) $team->id, 'name' => (string) $team->name],
            'scout_efficiency' => $efficiency,
            'scout_tier' => $tier,
            'desired_candidates' => $desired,
            'requested_roles' => $position !== '' ? [$position] : [],
            'minimum_overall' => $minOverall,
            'minimum_potential' => $minPotential,
            'budget' => (int) $team->academy_budget,
            'language' => $language,
        ], $payloadCandidates);

        $selected = self::applyYouthAiRanking($requestCandidates, $references, $result, $tier);
        foreach ($requests as $request) {
            $candidateRows = $requestCandidates[(int) $request->id] ?? null;
            if ($candidateRows === null) {
                continue;
            }
            $request->candidates_json = json_encode($candidateRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request->save(false, ['candidates_json', 'updated_at']);
        }

        if ($selected > 0 && (int) $team->user_id > 0) {
            self::notifyYouthRankingReady($team, $selected, $language);
        }

        return $selected;
    }

    /**
     * @param array<int,array<int,array<string,mixed>>> $requestCandidates
     * @param array<int,array{request_id:int,index:int}> $references
     * @param array{status:string,model:string,summary:string,ranked:array<int,array<string,mixed>>,raw?:string} $result
     */
    private static function applyYouthAiRanking(array &$requestCandidates, array $references, array $result, int $tier): int
    {
        $detailLimit = max(0, $tier - 1);
        $selected = 0;
        foreach ($result['ranked'] as $ranked) {
            $rankingId = (int) ($ranked['player_id'] ?? 0);
            $ref = $references[$rankingId] ?? null;
            if ($ref === null || !isset($requestCandidates[$ref['request_id']][$ref['index']])) {
                continue;
            }
            $candidate = &$requestCandidates[$ref['request_id']][$ref['index']];
            $candidate['ai_rank'] = max(1, (int) ($ranked['ai_rank'] ?? ($selected + 1)));
            $candidate['ai_score'] = max(0, min(100, (int) ($ranked['ai_score'] ?? 0)));
            $candidate['ai_reason'] = mb_substr(trim((string) ($ranked['ai_reason'] ?? '')), 0, 255);
            $candidate['ai_pros'] = array_slice(array_values(array_filter(array_map('strval', (array) ($ranked['pros'] ?? [])))), 0, $detailLimit);
            $candidate['ai_cons'] = array_slice(array_values(array_filter(array_map('strval', (array) ($ranked['cons'] ?? [])))), 0, $detailLimit);
            $candidate['ai_model'] = (string) $result['model'];
            $candidate['ai_ranked_at'] = time();
            unset($candidate);
            $selected++;
        }

        return $selected;
    }

    private static function notifyYouthRankingReady(Team $team, int $selected, string $language): void
    {
        $title = Yii::t('app', 'Youth scouting selection ready', [], $language);
        $body = Yii::t('app', '{count} academy candidate(s) selected by your scout.', ['count' => $selected], $language);
        NotificationService::notify(
            (int) $team->user_id,
            NewsItem::CAT_SYSTEM,
            '🎓',
            $title,
            $body,
            '/academy/scouting',
            1,
            "🎓 <b>" . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body)
        );
    }

    private static function candidateRankingId(int $requestId, int $index): int
    {
        return ($requestId * 1000) + $index + 1;
    }

    private static function teamLanguage(Team $team): string
    {
        return UserLanguage::of((int) $team->user_id);
    }

    /**
     * Create a youth player from a recruitment candidate.
     *
     * @param array<string,mixed> $candidate
     */
    public static function signCandidate(int $teamId, array $candidate): ?Player
    {
        $required = ['position', 'number', 'name', 'nationality', 'age', 'potential', 'growth_rate'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $candidate)) {
                return null;
            }
        }

        $player = self::instantiateYouthCandidate($teamId, $candidate);
        if (!$player->save(false)) {
            return null;
        }

        PlayerAttributeHelper::ensureInitialTalents($player);
        return $player;
    }

    /**
     * @param array<string,mixed> $candidate
     */
    private static function candidateCost(array $candidate, int $budgetSpent, int $index): int
    {
        $potential = max(55, (int) ($candidate['potential'] ?? 60));
        $age = max(15, (int) ($candidate['age'] ?? 16));
        $base = 8000 + (($potential - 55) * 900) + ((18 - min(18, $age)) * 1500);
        $budgetBonus = (int) round(max(0, $budgetSpent) * 0.25);
        return max(5000, $base + $budgetBonus + ($index * 1000));
    }

    /**
     * @return array<string,mixed>
     */
    private static function buildYouthCandidate(PlayerSeeder $seeder, int $number, string $requestedPosition = ''): array
    {
        $position = ($requestedPosition !== '' && in_array($requestedPosition, self::POSITIONS, true))
            ? $requestedPosition
            : self::POSITIONS[array_rand(self::POSITIONS)];
        $nationality = WorldData::pickNationality();
        $name        = WorldData::randomFirstName($nationality) . ' ' . WorldData::randomLastName();
        $age         = self::YOUTH_AGES[array_rand(self::YOUTH_AGES)];
        $potential   = random_int(55, 90);
        $growthRate  = round(mt_rand(80, 130) / 100, 2);

        $attrs  = $seeder->buildAttributes($position, $number, $name, $nationality);
        foreach (self::GROW_STATS as $stat) {
            $attrs[$stat] = max(10, (int) round($attrs[$stat] * 0.6));
        }
        $attrs['age'] = $age;
        $attrs['general_skill'] = (int) round(
            array_sum(array_map(fn($k) => $attrs[$k], ['skill_po','skill_df','skill_cn','skill_pa','skill_rg','skill_cr','skill_tc','skill_tr'])) / 8
        );
        $attrs['experience'] = max(1, (int) round(($age - 14) * 2));

        return array_merge($attrs, [
            'potential' => $potential,
            'growth_rate' => $growthRate,
        ]);
    }

    /**
     * Prefer missing roles before pure random generation.
     * This keeps Primavera rosters usable with 7x9 formations and prevents
     * legacy no-winger academies from staying without WG forever.
     *
     * @return string[]
     */
    private static function positionsToCreate(int $teamId, int $count): array
    {
        $rows = Player::find()
            ->select(['position', 'COUNT(*) AS c'])
            ->where(['team_id' => $teamId, 'is_youth' => 1])
            ->groupBy(['position'])
            ->asArray()
            ->all();

        $have = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        $existing = 0;
        foreach ($rows as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            $qty = (int) ($row['c'] ?? 0);
            if (array_key_exists($pos, $have)) {
                $have[$pos] = $qty;
                $existing += $qty;
            }
        }

        $target = min(self::MAX_YOUTH_SQUAD, $existing + $count);
        $desired = self::desiredComposition($target);

        $out = [];
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $pos) {
            while (count($out) < $count && $have[$pos] < $desired[$pos]) {
                $out[] = $pos;
                $have[$pos]++;
            }
        }

        while (count($out) < $count) {
            $out[] = self::POSITIONS[array_rand(self::POSITIONS)];
        }

        return $out;
    }

    /**
     * Minimum sensible role mix for youth rosters by target size.
     *
     * @return array{GK:int,DF:int,MF:int,WG:int,FW:int}
     */
    private static function desiredComposition(int $target): array
    {
        if ($target >= 16) {
            return ['GK' => 2, 'DF' => 5, 'MF' => 5, 'WG' => 2, 'FW' => 2];
        }
        if ($target >= 12) {
            return ['GK' => 2, 'DF' => 4, 'MF' => 3, 'WG' => 1, 'FW' => 2];
        }
        if ($target >= 8) {
            return ['GK' => 1, 'DF' => 3, 'MF' => 2, 'WG' => 1, 'FW' => 1];
        }
        return ['GK' => 1, 'DF' => 2, 'MF' => 2, 'WG' => 1, 'FW' => 1];
    }

    /**
     * @param array<string,mixed> $candidate
     */
    private static function instantiateYouthCandidate(int $teamId, array $candidate): Player
    {
        $player = new Player();
        $player->team_id = $teamId;
        $player->is_youth = 1;
        $player->is_academy_player = 1;
        $player->potential = (int) ($candidate['potential'] ?? 60);
        $player->growth_rate = (float) ($candidate['growth_rate'] ?? 1.0);
        $player->setAttributes($candidate, false);
        return $player;
    }

    /**
     * Promote a youth player to the first team.
     * Clears is_youth flag. Returns false if player not found or not youth.
     */
    public static function promotePlayer(int $playerId, int $teamId): bool
    {
        $player = Player::find()
            ->where(['id' => $playerId, 'team_id' => $teamId, 'is_youth' => 1])
            ->one();

        if (!$player) {
            return false;
        }

        // SIP-0294: promotion is always allowed; PROMOTION_MIN_OVR is now only a UI warning
        // threshold (see views/academy/roster.php), not a server-side gate.
        $player->is_youth = 0;
        if (!$player->save(false)) {
            return false;
        }

        $season = SeasonHelper::currentLeagueSeason();

        $hasContract = Contract::find()
            ->where(['player_id' => $player->id, 'team_id' => $teamId, 'status' => Contract::STATUS_ACTIVE])
            ->exists();

        if (!$hasContract) {
            $baseSalary = max(10000, (int) round($player->general_skill * 500, -3));
            $contract = new Contract();
            $contract->player_id       = $player->id;
            $contract->team_id         = $teamId;
            $contract->salary          = $baseSalary;
            $contract->season_start    = $season;
            $contract->season_end      = $season + 1;
            $contract->status          = Contract::STATUS_ACTIVE;
            $contract->termination_fee = Contract::calcTerminationFee($baseSalary, 1, 0.35);
            $contract->save(false);
        }

        // News event
        $userId = (int) Yii::$app->db->createCommand(
            'SELECT user_id FROM {{%team}} WHERE id=:t AND user_id IS NOT NULL',
            [':t' => $teamId]
        )->queryScalar();
        if ($userId > 0) {
            UserLanguage::run($userId, static fn () => NewsService::create(
                $userId,
                'academy',
                '🌟',
                Yii::t('app', '{name} promoted to the first team', ['name' => $player->name]),
                Yii::t('app', '{name} (OVR {ovr}) has been promoted from the youth squad to the first team.', [
                    'name' => $player->name,
                    'ovr' => $player->general_skill,
                ]),
                '/team/index',
                1
            ));
        }

        return true;
    }

    /**
     * Emit a milestone news item for a youth player who reached a new general_skill threshold.
     * Called internally after developPlayers() when crossing 50/60/70.
     */
    public static function emitMilestoneNews(Player $player, int $prevSkill): void
    {
        $milestones = [70 => '🌟', 60 => '⚡', 50 => '📈'];
        foreach ($milestones as $threshold => $icon) {
            if ($prevSkill < $threshold && (int) $player->general_skill >= $threshold) {
                $team = $player->team;
                if (!$team) return;
                // Only notify the human manager
                $userId = (int) Yii::$app->db->createCommand(
                    'SELECT user_id FROM {{%team}} WHERE id = :id AND user_id IS NOT NULL',
                    [':id' => $team->id]
                )->queryScalar();
                if ($userId > 0) {
                    UserLanguage::run($userId, static fn () => NewsService::create(
                        $userId,
                        'academy',
                        $icon,
                        Yii::t('app', 'Growing talent: {name}', ['name' => $player->name]),
                        Yii::t('app', 'Your youth player {name} reached OVR {overall}. Potential: {potential}.', [
                            'name' => $player->name,
                            'overall' => $player->general_skill,
                            'potential' => $player->potential,
                        ]),
                        '/academy/index',
                        1
                    ));
                }
                break; // only fire for the highest crossed threshold
            }
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private static function nextYouthNumbers(int $teamId): array
    {
        $used = Player::find()
            ->select('number')
            ->where(['team_id' => $teamId])
            ->column();
        $used = array_map('intval', $used);

        $numbers = [];
        $n = 1;
        while (count($numbers) < self::MAX_YOUTH_SQUAD && $n <= 99) {
            if (!in_array($n, $used, true)) {
                $numbers[] = $n;
            }
            $n++;
        }
        return $numbers;
    }
}
