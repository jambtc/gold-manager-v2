<?php

declare(strict_types=1);

namespace app\components;

use app\models\BoardMandate;
use app\models\Competition;
use app\models\ManagerReputation;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0150: Board mandate assignment and evaluation.
 */
final class BoardMandateService
{
    /**
     * Assign a new mandate for a human team entering the given season.
     * If a mandate for that team+season already exists it is kept, re-targeted to
     * this league when it was assigned for another one (issue #80).
     */
    public static function assignForTeam(int $teamId, int $competitionId, int $season): ?BoardMandate
    {
        $existing = BoardMandate::findOne(['team_id' => $teamId, 'season' => $season]);
        if ($existing) {
            self::realignToLeague($existing, $competitionId);

            return $existing;
        }

        $team = Team::findOne($teamId);
        if (!$team || !$team->user_id) {
            return null;
        }

        $competition = Competition::findOne($competitionId);
        if (!$competition) {
            return null;
        }

        $tier = (int) $competition->tier;
        $rep  = ManagerReputation::findOne(['team_id' => $teamId]);
        $repTier = $rep ? (string) $rep->tier : ManagerReputation::TIER_UNKNOWN;

        [$objective, $bonus, $penaltyPct] = self::determineObjective($repTier, $tier, $teamId, $competitionId, $season);

        $mandate = new BoardMandate();
        $mandate->team_id        = $teamId;
        $mandate->competition_id = $competitionId;
        $mandate->season         = $season;
        $mandate->objective      = $objective;
        $mandate->budget_bonus   = $bonus;
        $mandate->penalty_pct    = $penaltyPct;
        $mandate->status         = BoardMandate::STATUS_ACTIVE;
        $mandate->save(false);

        // News notification
        $userId = (int) $team->user_id;
        $compName = Competition::TIER_NAMES[$tier] ?? "Tier $tier";
        UserLanguage::run($userId, static fn () => NewsService::create(
            $userId,
            'club',
            '📋',
            Yii::t('app', 'New board mandate'),
            Yii::t('app', 'The board expects you to {objective} in {competition} this season. Bonus: €{bonus} | Penalty: {pct}% budget cut on failure.', [
                'objective'   => (new BoardMandate(['objective' => $objective]))->objectiveLabel(),
                'competition' => $compName,
                'bonus'       => number_format($bonus, 0, ',', '.'),
                'pct'         => $penaltyPct,
            ]),
            '/site/objectives',
            2
        ));

        return $mandate;
    }

    /**
     * Issue #80: re-target an active mandate that was assigned for a league the team
     * no longer plays (it was promoted or relegated at the rollover). Objective, bonus
     * and penalty are recomputed for the league the team is in now; no news is sent.
     * Returns true when the mandate was changed.
     */
    public static function realignToLeague(BoardMandate $mandate, int $competitionId): bool
    {
        if ($mandate->status !== BoardMandate::STATUS_ACTIVE || (int) $mandate->competition_id === $competitionId) {
            return false;
        }

        $competition = Competition::findOne($competitionId);
        if (!$competition) {
            return false;
        }

        $teamId = (int) $mandate->team_id;
        $rep = ManagerReputation::findOne(['team_id' => $teamId]);
        $repTier = $rep ? (string) $rep->tier : ManagerReputation::TIER_UNKNOWN;

        [$objective, $bonus, $penaltyPct] = self::determineObjective($repTier, (int) $competition->tier, $teamId, $competitionId, (int) $mandate->season);

        $mandate->competition_id = $competitionId;
        $mandate->objective      = $objective;
        $mandate->budget_bonus   = $bonus;
        $mandate->penalty_pct    = $penaltyPct;

        return $mandate->save(false, ['competition_id', 'objective', 'budget_bonus', 'penalty_pct']);
    }

    /**
     * Evaluate a team's active mandate for the completed season.
     * Applies bonus or penalty to budget and marks mandate as met/failed.
     *
     * @param int[] $rankedTeamIds  Ranked from 1st to last (index 0 = 1st place)
     */
    public static function evaluate(int $teamId, int $season, array $rankedTeamIds): void
    {
        $mandate = BoardMandate::findOne([
            'team_id' => $teamId,
            'season'  => $season,
            'status'  => BoardMandate::STATUS_ACTIVE,
        ]);
        if (!$mandate) {
            return;
        }

        $finalPosition = array_search($teamId, $rankedTeamIds, true);
        if ($finalPosition === false) {
            return;
        }
        $finalPosition = (int) $finalPosition + 1; // 1-based
        $totalTeams = count($rankedTeamIds);

        $achieved = $mandate->isAchieved($finalPosition, $totalTeams);

        $team = Team::findOne($teamId);
        if (!$team || !$team->user_id) {
            return;
        }

        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            if ($achieved) {
                $mandate->status = BoardMandate::STATUS_MET;
                $mandate->save(false);
                if ($mandate->budget_bonus > 0) {
                    $db->createCommand('UPDATE {{%team}} SET budget = budget + :b WHERE id = :t', [
                        ':b' => $mandate->budget_bonus,
                        ':t' => $teamId,
                    ])->execute();
                    // Issue #39: every budget change shows up in the movements.
                    TeamTransaction::log($teamId, TeamTransaction::CAT_BOARD_MANDATE, (int) $mandate->budget_bonus, 'Bonus obiettivo del consiglio raggiunto');
                }
            } else {
                $mandate->status = BoardMandate::STATUS_FAILED;
                $mandate->save(false);
                if ($mandate->penalty_pct > 0) {
                    $before = (int) $db->createCommand('SELECT budget FROM {{%team}} WHERE id = :t FOR UPDATE', [':t' => $teamId])->queryScalar();
                    $db->createCommand(
                        'UPDATE {{%team}} SET budget = GREATEST(0, FLOOR(budget * (1 - :pct / 100))) WHERE id = :t',
                        [':pct' => $mandate->penalty_pct, ':t' => $teamId]
                    )->execute();
                    $after = (int) $db->createCommand('SELECT budget FROM {{%team}} WHERE id = :t', [':t' => $teamId])->queryScalar();
                    TeamTransaction::log($teamId, TeamTransaction::CAT_BOARD_MANDATE, $after - $before, 'Penalità obiettivo del consiglio mancato');
                }
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            Yii::warning('BoardMandateService::evaluate failed: ' . $e->getMessage(), __METHOD__);
            return;
        }

        // Reload budget
        $team->refresh();
        $userId = (int) $team->user_id;
        UserLanguage::run($userId, static fn () => self::notifyMandateOutcome($userId, $mandate, $achieved, $finalPosition));
    }

    private static function notifyMandateOutcome(int $userId, BoardMandate $mandate, bool $achieved, int $finalPosition): void
    {
        $objLabel = $mandate->objectiveLabel();

        if ($achieved) {
            $msg = Yii::t('app', 'Mandate met: {objective} (pos. {pos}). Budget bonus: +€{bonus}.', [
                'objective' => $objLabel,
                'pos'       => $finalPosition,
                'bonus'     => number_format($mandate->budget_bonus, 0, ',', '.'),
            ]);
            NewsService::create($userId, 'club', '🏆', Yii::t('app', 'Board mandate achieved'), $msg, '/site/objectives', 2);
        } else {
            $msg = Yii::t('app', 'Mandate failed: {objective} (pos. {pos}). Budget cut: -{pct}%.', [
                'objective' => $objLabel,
                'pos'       => $finalPosition,
                'pct'       => $mandate->penalty_pct,
            ]);
            NewsService::create($userId, 'club', '❌', Yii::t('app', 'Board mandate failed'), $msg, '/site/objectives', 2);
        }
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @return array{0: string, 1: int, 2: int}  [objective, bonus, penaltyPct]
     */
    private static function determineObjective(string $repTier, int $compTier, int $teamId, int $competitionId, int $season): array
    {
        // Check if team was champion last season (position 1 in the same competition)
        $wasChampion = $compTier === Competition::TIER_A && self::lastSeasonPosition($teamId, $competitionId, $season) === 1;

        if ($wasChampion && in_array($repTier, [ManagerReputation::TIER_RESPECTED, ManagerReputation::TIER_ELITE], true)) {
            return [BoardMandate::OBJ_CHAMPION, 500_000, 20];
        }

        return match (true) {
            // Elite/Respected in Serie A
            in_array($repTier, [ManagerReputation::TIER_RESPECTED, ManagerReputation::TIER_ELITE], true) && $compTier === Competition::TIER_A
                => [BoardMandate::OBJ_TOP3, 300_000, 15],

            // Elite/Respected in Serie B
            in_array($repTier, [ManagerReputation::TIER_RESPECTED, ManagerReputation::TIER_ELITE], true) && $compTier === Competition::TIER_B
                => [BoardMandate::OBJ_TOP3, 200_000, 12],

            // Elite/Respected in Serie C
            in_array($repTier, [ManagerReputation::TIER_RESPECTED, ManagerReputation::TIER_ELITE], true) && $compTier === Competition::TIER_C
                => [BoardMandate::OBJ_TOP5, 100_000, 8],

            // Reliable in Serie A
            $repTier === ManagerReputation::TIER_RELIABLE && $compTier === Competition::TIER_A
                => [BoardMandate::OBJ_TOP3, 250_000, 15],

            // Reliable in Serie B
            $repTier === ManagerReputation::TIER_RELIABLE && $compTier === Competition::TIER_B
                => [BoardMandate::OBJ_TOP5, 150_000, 10],

            // Unknown/Rising in Serie A
            $compTier === Competition::TIER_A
                => [BoardMandate::OBJ_TOP5, 150_000, 10],

            // Unknown/Rising in Serie B
            $compTier === Competition::TIER_B
                => [BoardMandate::OBJ_TOP5, 100_000, 8],

            // Serie C (any tier)
            default
                => [BoardMandate::OBJ_AVOID_RELEGATION, 50_000, 5],
        };
    }

    private static function lastSeasonPosition(int $teamId, int $competitionId, int $newSeason): int
    {
        $pos = Yii::$app->db->createCommand(
            'SELECT final_position FROM {{%standing_archive}} WHERE team_id=:t AND competition_id=:c AND season=:s LIMIT 1',
            [':t' => $teamId, ':c' => $competitionId, ':s' => $newSeason - 1]
        )->queryScalar();

        return $pos ? (int) $pos : 999;
    }
}
