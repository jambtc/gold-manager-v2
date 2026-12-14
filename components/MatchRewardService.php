<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Team;
use Yii;
use yii\db\Query;

/**
 * SIP-0222/SIP-0213 — Post-match rewards for senior fixtures.
 *
 * Official result missions (win/noloss/clean/goals) and per-match achievement checks used
 * to live inline in MatchEngine::finalizeMatch, which only runs when the PHP tick finishes
 * a match. Official fixtures are settled by the Go worker, so those rewards never fired.
 *
 * This service centralises that logic behind one idempotent entry point. It is invoked
 * three ways, all converging here so a reward is applied exactly once:
 *   - the Go worker enqueues a `match.rewards` orchestrator event on finish (near real-time);
 *   - the `game/apply-match-rewards` console command (manual run / safety-net reconcile);
 *   - MatchEngine::finalizeMatch, for any match the PHP engine still finishes itself.
 *
 * Idempotency uses the fixture.rewards_applied flag, claimed with a conditional UPDATE so
 * concurrent callers cannot double-credit.
 */
final class MatchRewardService
{
    /** Youth/admin fixtures never grant manager missions. Friendlies grant activity only. */
    private const EXCLUDED_TYPES = ['youth', 'admin_test'];

    /**
     * Apply rewards for one official or friendly senior fixture, exactly once.
     *
     * @return bool true if this call is the one that credited the fixture.
     */
    public static function applyForFixture(Fixture $fixture): bool
    {
        $type = (string) ($fixture->competition->type ?? '');
        if (in_array($type, self::EXCLUDED_TYPES, true)) {
            return false;
        }
        if ((int) $fixture->status !== Fixture::STATUS_FINISHED) {
            return false;
        }
        if ($fixture->home_score === null || $fixture->away_score === null) {
            return false;
        }

        // Claim the fixture: only the caller that flips 0 -> 1 proceeds.
        $claimed = Yii::$app->db->createCommand()->update(
            '{{%fixture}}',
            ['rewards_applied' => 1],
            ['and', ['id' => (int) $fixture->id], ['rewards_applied' => 0]]
        )->execute();
        if ($claimed !== 1) {
            return false;
        }

        self::applyForSides(
            $fixture,
            (int) $fixture->home_score,
            (int) $fixture->away_score,
            $type !== 'friendly'
        );

        // Rivalry/reputation are derived projections. Keep match rewards successful even
        // if their refresh fails; the daily orchestrator rebuild is the safety net.
        if ($type !== 'friendly') {
            try {
                ReputationService::syncAfterFixture($fixture);
            } catch (\Throwable $e) {
                Yii::warning(
                    'Post-match rivalry sync failed for fixture ' . (int) $fixture->id . ': ' . $e->getMessage(),
                    'reputation'
                );
            }
        }

        // SIP-0289 DEP-10: same resilience pattern as the rivalry sync above — a
        // failed roll must not undo the rewards this call already committed.
        try {
            StadiumDamageService::rollForFixture($fixture);
        } catch (\Throwable $e) {
            Yii::warning(
                'Post-match stadium damage roll failed for fixture ' . (int) $fixture->id . ': ' . $e->getMessage(),
                'stadium-damage'
            );
        }

        return true;
    }

    /**
     * Reconcile every official finished fixture whose rewards were never applied.
     *
     * @return int number of fixtures credited by this run.
     */
    public static function applyPending(int $limit = 500): int
    {
        $ids = self::pendingOfficialQuery()
            ->select('f.id')
            ->orderBy(['f.match_date' => SORT_ASC])
            ->limit($limit)
            ->column();

        $applied = 0;
        foreach ($ids as $id) {
            $fixture = Fixture::findOne((int) $id);
            if ($fixture !== null && self::applyForFixture($fixture)) {
                $applied++;
            }
        }

        return $applied;
    }

    /**
     * Operational health for official finished fixtures involving at least one human team.
     *
     * CPU-only fixtures are still reconciled by applyPending(), but do not page an operator:
     * this health signal tracks rewards visible to a manager.
     *
     * @return array{count:int,fixture_ids:list<int>,oldest_match_at:int|null}
     */
    public static function pendingOfficialHumanHealth(int $sampleLimit = 20): array
    {
        $query = self::pendingOfficialQuery()
            ->innerJoin('{{%team}} home_team', 'home_team.id = f.home_team_id')
            ->innerJoin('{{%team}} away_team', 'away_team.id = f.away_team_id')
            ->andWhere([
                'or',
                ['home_team.is_cpu' => 0],
                ['away_team.is_cpu' => 0],
            ]);

        $count = (int) (clone $query)->count('*');
        $oldest = (clone $query)->min('f.match_date');
        $ids = (clone $query)
            ->select('f.id')
            ->orderBy(['f.match_date' => SORT_ASC, 'f.id' => SORT_ASC])
            ->limit(max(1, $sampleLimit))
            ->column();

        return [
            'count' => $count,
            'fixture_ids' => array_map('intval', $ids),
            'oldest_match_at' => $oldest === false || $oldest === null ? null : (int) $oldest,
        ];
    }

    private static function pendingOfficialQuery(): Query
    {
        return (new Query())
            ->from('{{%fixture}} f')
            ->innerJoin('{{%competition}} c', 'c.id = f.competition_id')
            ->where(['f.status' => Fixture::STATUS_FINISHED, 'f.rewards_applied' => 0])
            ->andWhere(['not in', 'c.type', ['friendly', 'youth', 'admin_test']]);
    }

    /**
     * The reward payload itself: achievements + weekly mission increments for each human
     * side. Every side is isolated so one manager's failure never blocks the other.
     */
    private static function applyForSides(
        Fixture $fixture,
        int $homeScore,
        int $awayScore,
        bool $resultRewards
    ): void {
        foreach (
            [
            [(int) $fixture->home_team_id, $homeScore, $awayScore, 'home'],
            [(int) $fixture->away_team_id, $awayScore, $homeScore, 'away'],
            ] as [$teamId, $goalsFor, $goalsAgainst, $side]
        ) {
            try {
                $userId = Team::find()
                    ->select('user_id')
                    ->where(['id' => $teamId, 'is_cpu' => 0])
                    ->scalar();
                if (!$userId) {
                    continue;
                }
                $uid = (int) $userId;

                WeeklyMissionService::increment($uid, 'match');

                if ($resultRewards) {
                    AchievementService::checkMatchResult($uid, $teamId);
                    if ($goalsFor > $goalsAgainst) {
                        WeeklyMissionService::increment($uid, 'win');
                    }
                    if ($goalsFor >= $goalsAgainst) {
                        WeeklyMissionService::increment($uid, 'noloss');
                    }
                    if ($goalsAgainst === 0) {
                        WeeklyMissionService::increment($uid, 'clean');
                    }
                    if ($goalsFor > 0) {
                        WeeklyMissionService::increment($uid, 'goals', $goalsFor);
                    }
                }
                if (self::youngPlayerAppeared((int) $fixture->id, (string) $side)) {
                    WeeklyMissionService::increment($uid, 'young_player');
                }
            } catch (\Throwable) {
            }
        }
    }

    /** A starter or substitute aged 21 or under counts as fielded. */
    private static function youngPlayerAppeared(int $fixtureId, string $side): bool
    {
        $state = MatchState::findOne(['fixture_id' => $fixtureId]);
        $formationId = $state === null
            ? 0
            : ($side === 'home'
                ? (int) $state->home_formation_id
                : (int) $state->away_formation_id);

        if (
            $formationId > 0 && FormationSlot::find()
            ->alias('fs')
            ->innerJoin(['p' => Player::tableName()], 'p.id = fs.player_id')
            ->where(['fs.formation_id' => $formationId])
            ->andWhere(['<=', 'p.age', 21])
            ->exists()
        ) {
            return true;
        }

        return MatchEvent::find()
            ->alias('me')
            ->innerJoin(['p' => Player::tableName()], 'p.id = me.player_id')
            ->where([
                'me.fixture_id' => $fixtureId,
                'me.team_side' => $side,
                'me.type' => MatchEvent::TYPE_SUBSTITUTION,
            ])
            ->andWhere(['<=', 'p.age', 21])
            ->exists();
    }
}
