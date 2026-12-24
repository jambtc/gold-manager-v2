<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubRivalry;
use app\models\Fixture;
use app\models\ManagerReputation;
use app\models\ManagerRivalry;
use app\models\NewsItem;
use app\models\Team;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0101 baseline: recalculates manager reputation and club rivalries
 * from existing match history without affecting gameplay balance.
 */
final class ReputationService
{
    private const COMPETITION_TYPE = 'league';

    /** @return array{managers:int,rivalries:int,manager_rivalries:int,news:int} */
    public static function rebuildAll(bool $emitNews = true): array
    {
        $managers = self::rebuildManagerReputations($emitNews);
        $result = self::rebuildClubRivalries(null, null, $emitNews);
        $managerRivalries = self::rebuildManagerRivalries();

        return [
            'managers'          => $managers,
            'rivalries'         => $result['rivalries'],
            'manager_rivalries' => $managerRivalries,
            'news'              => $result['news'],
        ];
    }

    /**
     * Refresh only the materialized records affected by one finished league fixture.
     * Returns false for friendlies, youth matches and unfinished fixtures.
     */
    public static function syncAfterFixture(Fixture $fixture, bool $emitNews = true): bool
    {
        if ((int) $fixture->status !== Fixture::STATUS_FINISHED
            || $fixture->home_score === null
            || $fixture->away_score === null
            || (string) ($fixture->competition->type ?? '') !== self::COMPETITION_TYPE
        ) {
            return false;
        }

        $homeTeamId = (int) $fixture->home_team_id;
        $awayTeamId = (int) $fixture->away_team_id;
        self::rebuildClubRivalries($homeTeamId, $awayTeamId, $emitNews);

        $teams = Team::find()
            ->where(['id' => [$homeTeamId, $awayTeamId]])
            ->indexBy('id')
            ->all();
        $homeTeam = $teams[$homeTeamId] ?? null;
        $awayTeam = $teams[$awayTeamId] ?? null;

        foreach ([$homeTeam, $awayTeam] as $team) {
            if ($team !== null && !$team->is_cpu && $team->user_id !== null) {
                self::rebuildManagerReputation($team, $emitNews);
            }
        }

        if ($homeTeam !== null && $awayTeam !== null
            && !$homeTeam->is_cpu && !$awayTeam->is_cpu
            && $homeTeam->user_id !== null && $awayTeam->user_id !== null
            && (int) $homeTeam->user_id !== (int) $awayTeam->user_id
        ) {
            self::rebuildManagerRivalries((int) $homeTeam->user_id, (int) $awayTeam->user_id);
        }

        return true;
    }

    private static function rebuildManagerRivalries(?int $userA = null, ?int $userB = null): int
    {
        $count = 0;

        $pairFilter = '';
        $params = [
            ':finished' => Fixture::STATUS_FINISHED,
            ':competition_type' => self::COMPETITION_TYPE,
        ];
        if ($userA !== null && $userB !== null) {
            $pairFilter = ' AND LEAST(ht.user_id, at.user_id) = :user_a
                            AND GREATEST(ht.user_id, at.user_id) = :user_b';
            $params[':user_a'] = min($userA, $userB);
            $params[':user_b'] = max($userA, $userB);
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT
                LEAST(ht.user_id, at.user_id)    AS user_a_id,
                GREATEST(ht.user_id, at.user_id) AS user_b_id,
                COUNT(*) AS matches_played,
                SUM(CASE
                    WHEN LEAST(ht.user_id, at.user_id) = ht.user_id AND f.home_score > f.away_score THEN 1
                    WHEN LEAST(ht.user_id, at.user_id) = at.user_id AND f.away_score > f.home_score THEN 1
                    ELSE 0 END) AS user_a_wins,
                SUM(CASE
                    WHEN GREATEST(ht.user_id, at.user_id) = ht.user_id AND f.home_score > f.away_score THEN 1
                    WHEN GREATEST(ht.user_id, at.user_id) = at.user_id AND f.away_score > f.home_score THEN 1
                    ELSE 0 END) AS user_b_wins,
                SUM(CASE WHEN f.home_score = f.away_score THEN 1 ELSE 0 END) AS draws,
                SUM(COALESCE(f.home_score, 0) + COALESCE(f.away_score, 0)) AS goals_total,
                MAX(f.id) AS last_fixture_id
             FROM {{%fixture}} f
             JOIN {{%competition}} c ON c.id = f.competition_id
             JOIN {{%team}} ht ON ht.id = f.home_team_id AND ht.user_id IS NOT NULL AND ht.is_cpu = 0
             JOIN {{%team}} at ON at.id = f.away_team_id AND at.user_id IS NOT NULL AND at.is_cpu = 0
             WHERE f.status = :finished
               AND c.type = :competition_type
               AND f.home_score IS NOT NULL
               AND f.away_score IS NOT NULL
               AND ht.user_id != at.user_id
               ' . $pairFilter . '
             GROUP BY LEAST(ht.user_id, at.user_id), GREATEST(ht.user_id, at.user_id)
             HAVING COUNT(*) >= 2',
            $params
        )->queryAll();

        foreach ($rows as $row) {
            $userAId  = (int) $row['user_a_id'];
            $userBId  = (int) $row['user_b_id'];
            $matches  = (int) $row['matches_played'];
            $goals    = (int) $row['goals_total'];
            $draws    = (int) $row['draws'];
            $score    = min(100, ($matches * 12) + $goals + ($draws * 3));

            $rivalry = ManagerRivalry::findOne(['user_a_id' => $userAId, 'user_b_id' => $userBId])
                ?? new ManagerRivalry();
            $rivalry->user_a_id      = $userAId;
            $rivalry->user_b_id      = $userBId;
            $rivalry->score          = $score;
            $rivalry->matches_played = $matches;
            $rivalry->user_a_wins    = (int) $row['user_a_wins'];
            $rivalry->user_b_wins    = (int) $row['user_b_wins'];
            $rivalry->draws          = $draws;
            $rivalry->goals_total    = $goals;
            $rivalry->last_fixture_id = (int) $row['last_fixture_id'];
            $rivalry->updated_at     = time();
            $rivalry->save(false);
            $count++;
        }

        return $count;
    }

    private static function rebuildManagerReputations(bool $emitNews): int
    {
        $count = 0;
        $teams = Team::find()
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->all();

        foreach ($teams as $team) {
            self::rebuildManagerReputation($team, $emitNews);
            $count++;
        }

        return $count;
    }

    private static function rebuildManagerReputation(Team $team, bool $emitNews): void
    {
        $userId = (int) $team->user_id;
        $teamId = (int) $team->id;
        $wins = self::countTeamResults($teamId, 'win');
        $draws = self::countTeamResults($teamId, 'draw');
        $losses = self::countTeamResults($teamId, 'loss');
        $cleanSheets = self::countCleanSheets($teamId);
        $promotions = self::countPromotions($userId);
        $score = max(0, min(100, 25 + ($wins * 2) + $draws + ($cleanSheets * 2) + ($promotions * 10) - $losses));
        $tier = self::tierForScore($score);

        $row = ManagerReputation::findOne(['user_id' => $userId]) ?? new ManagerReputation();
        $oldTier = $row->isNewRecord ? ManagerReputation::TIER_UNKNOWN : (string) $row->tier;
        $row->user_id = $userId;
        $row->team_id = $teamId;
        $row->score = $score;
        $row->tier = $tier;
        $row->wins = $wins;
        $row->draws = $draws;
        $row->losses = $losses;
        $row->clean_sheets = $cleanSheets;
        $row->promotions = $promotions;
        $row->updated_at = time();
        $row->save(false);

        if ($emitNews && $oldTier !== $tier && $tier !== ManagerReputation::TIER_UNKNOWN) {
            self::createReputationNews($userId, $team, $tier, $score);
        }
    }

    /** @return array{rivalries:int,news:int} */
    private static function rebuildClubRivalries(?int $firstTeamId, ?int $secondTeamId, bool $emitNews): array
    {
        $rivalries = 0;
        $news = 0;

        $pairFilter = '';
        $params = [
            ':finished' => Fixture::STATUS_FINISHED,
            ':competition_type' => self::COMPETITION_TYPE,
        ];
        if ($firstTeamId !== null && $secondTeamId !== null) {
            $pairFilter = ' AND LEAST(f.home_team_id, f.away_team_id) = :team_a
                            AND GREATEST(f.home_team_id, f.away_team_id) = :team_b';
            $params[':team_a'] = min($firstTeamId, $secondTeamId);
            $params[':team_b'] = max($firstTeamId, $secondTeamId);
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT
                LEAST(f.home_team_id, f.away_team_id) AS team_a_id,
                GREATEST(f.home_team_id, f.away_team_id) AS team_b_id,
                COUNT(*) AS matches_played,
                SUM(CASE
                    WHEN f.home_team_id < f.away_team_id AND f.home_score > f.away_score THEN 1
                    WHEN f.away_team_id < f.home_team_id AND f.away_score > f.home_score THEN 1
                    ELSE 0 END) AS team_a_wins,
                SUM(CASE
                    WHEN f.home_team_id > f.away_team_id AND f.home_score > f.away_score THEN 1
                    WHEN f.away_team_id > f.home_team_id AND f.away_score > f.home_score THEN 1
                    ELSE 0 END) AS team_b_wins,
                SUM(CASE WHEN f.home_score = f.away_score THEN 1 ELSE 0 END) AS draws,
                SUM(COALESCE(f.home_score, 0) + COALESCE(f.away_score, 0)) AS goals_total,
                MAX(f.id) AS last_fixture_id
             FROM {{%fixture}} f
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE f.status = :finished
               AND c.type = :competition_type
               AND f.home_score IS NOT NULL
               AND f.away_score IS NOT NULL
               ' . $pairFilter . '
             GROUP BY LEAST(f.home_team_id, f.away_team_id), GREATEST(f.home_team_id, f.away_team_id)
             HAVING COUNT(*) >= 2',
            $params
        )->queryAll();

        foreach ($rows as $row) {
            $teamAId = (int) $row['team_a_id'];
            $teamBId = (int) $row['team_b_id'];
            $matches = (int) $row['matches_played'];
            $goals = (int) $row['goals_total'];
            $draws = (int) $row['draws'];
            $score = min(100, ($matches * 12) + $goals + ($draws * 3));

            $rivalry = ClubRivalry::findBetween($teamAId, $teamBId) ?? new ClubRivalry();
            $wasImportant = !$rivalry->isNewRecord && (int) $rivalry->score >= 40;
            $rivalry->team_a_id = $teamAId;
            $rivalry->team_b_id = $teamBId;
            $rivalry->score = $score;
            $rivalry->matches_played = $matches;
            $rivalry->team_a_wins = (int) $row['team_a_wins'];
            $rivalry->team_b_wins = (int) $row['team_b_wins'];
            $rivalry->draws = $draws;
            $rivalry->goals_total = $goals;
            $rivalry->last_fixture_id = (int) $row['last_fixture_id'];
            $rivalry->updated_at = time();
            $rivalry->save(false);
            $rivalries++;

            if ($emitNews && !$wasImportant && $score >= 40) {
                $news += self::createRivalryNews($rivalry);
            }
        }

        return ['rivalries' => $rivalries, 'news' => $news];
    }

    private static function countTeamResults(int $teamId, string $type): int
    {
        $condition = match ($type) {
            'win' => '((f.home_team_id = :t AND f.home_score > f.away_score) OR (f.away_team_id = :t2 AND f.away_score > f.home_score))',
            'loss' => '((f.home_team_id = :t AND f.home_score < f.away_score) OR (f.away_team_id = :t2 AND f.away_score < f.home_score))',
            default => '((f.home_team_id = :t OR f.away_team_id = :t2) AND f.home_score = f.away_score)',
        };

        return (int) Yii::$app->db->createCommand(
            "SELECT COUNT(*)
             FROM {{%fixture}} f
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE f.status = :finished
               AND c.type = :competition_type
               AND {$condition}",
            [
                ':finished' => Fixture::STATUS_FINISHED,
                ':competition_type' => self::COMPETITION_TYPE,
                ':t' => $teamId,
                ':t2' => $teamId,
            ]
        )->queryScalar();
    }

    private static function countCleanSheets(int $teamId): int
    {
        return (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*)
             FROM {{%fixture}} f
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE f.status = :finished
               AND c.type = :competition_type
               AND ((f.home_team_id = :t AND f.away_score = 0)
                 OR (f.away_team_id = :t2 AND f.home_score = 0))',
            [
                ':finished' => Fixture::STATUS_FINISHED,
                ':competition_type' => self::COMPETITION_TYPE,
                ':t' => $teamId,
                ':t2' => $teamId,
            ]
        )->queryScalar();
    }

    private static function countPromotions(int $userId): int
    {
        return (int) Yii::$app->db->createCommand(
            "SELECT COUNT(*) FROM {{%manager_achievement}}
             WHERE user_id = :u AND code IN ('first_promotion', 'top_flight')",
            [':u' => $userId]
        )->queryScalar();
    }

    private static function tierForScore(int $score): string
    {
        return match (true) {
            $score >= 80 => ManagerReputation::TIER_ELITE,
            $score >= 60 => ManagerReputation::TIER_RESPECTED,
            $score >= 40 => ManagerReputation::TIER_RELIABLE,
            $score >= 20 => ManagerReputation::TIER_RISING,
            default => ManagerReputation::TIER_UNKNOWN,
        };
    }

    private static function createReputationNews(int $userId, Team $team, string $tier, int $score): void
    {
        UserLanguage::run($userId, static fn () => NewsService::create(
            $userId,
            NewsItem::CAT_SYSTEM,
            'REP',
            Yii::t('app', '{team} manager reputation is now {tier}', ['team' => $team->name, 'tier' => $tier]),
            Yii::t('app', 'Your reputation score has reached {score}/100. Results, clean sheets and promotions shape how the football world sees you.', ['score' => $score]),
            Url::to(['/site/index']),
            1
        ));
    }

    private static function createRivalryNews(ClubRivalry $rivalry): int
    {
        $teams = Team::find()->where(['id' => [$rivalry->team_a_id, $rivalry->team_b_id]])->indexBy('id')->all();
        $teamA = $teams[$rivalry->team_a_id] ?? null;
        $teamB = $teams[$rivalry->team_b_id] ?? null;
        if (!$teamA || !$teamB) {
            return 0;
        }

        $created = 0;
        foreach ([$teamA, $teamB] as $team) {
            if (!$team->user_id) {
                continue;
            }
            UserLanguage::run((int) $team->user_id, static fn () => NewsService::create(
                (int) $team->user_id,
                NewsItem::CAT_MATCH,
                'RIV',
                Yii::t('app', 'A rivalry is growing: {a} vs {b}', ['a' => $teamA->name, 'b' => $teamB->name]),
                Yii::t('app', 'After {matches} meetings and {goals} goals, this fixture is starting to feel personal.', [
                    'matches' => (int) $rivalry->matches_played,
                    'goals' => (int) $rivalry->goals_total,
                ]),
                Url::to(['/fixture/index']),
                1
            ));
            $created++;
        }

        return $created;
    }
}
