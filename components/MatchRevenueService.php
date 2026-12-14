<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubInfrastructure;
use app\models\Fixture;
use app\models\Stadium;
use app\models\Standing;
use app\models\TeamTransaction;
use Yii;

final class MatchRevenueService
{
    public static function estimateForTeam(
        ?Fixture $fixture,
        ?Stadium $stadium,
        int $teamId,
        float $attendanceFactor = 0.7
    ): int {
        if ($fixture === null || $stadium === null || (int) $fixture->home_team_id !== $teamId) {
            return 0;
        }

        return $stadium->calculateMatchRevenue($attendanceFactor);
    }

    public static function creditFixture(Fixture $fixture, ?int $now = null, ?float $attendanceOverride = null): int
    {
        $now ??= time();

        return (int) Yii::$app->db->transaction(static function () use ($fixture, $now, $attendanceOverride): int {
            $row = Yii::$app->db->createCommand(
                'SELECT f.id, f.status, f.revenue_credited, f.home_team_id, f.away_team_id,
                        f.competition_id, f.match_date, f.friendly_spectators,
                        c.type AS competition_type, at.name AS away_name
                 FROM {{%fixture}} f
                 JOIN {{%competition}} c ON c.id = f.competition_id
                 LEFT JOIN {{%team}} at ON at.id = f.away_team_id
                 WHERE f.id = :id
                 FOR UPDATE',
                [':id' => (int) $fixture->id]
            )->queryOne();

            if (!$row || (int) $row['status'] !== Fixture::STATUS_FINISHED || (int) $row['revenue_credited'] === 1) {
                return 0;
            }

            $competitionType = (string) ($row['competition_type'] ?? '');
            if (in_array($competitionType, ['admin_test', 'youth'], true)) {
                self::markCredited((int) $row['id']);
                return 0;
            }

            $stadium = Stadium::findOne(['team_id' => (int) $row['home_team_id']]);
            if (!$stadium) {
                self::markCredited((int) $row['id']);
                return 0;
            }

            if ($competitionType === 'friendly' && $row['friendly_spectators'] !== null) {
                $revenue = (int) ((int) $row['friendly_spectators'] * (int) $stadium->friendly_ticket_price);
            } elseif ($competitionType !== 'friendly') {
                $attendance = $attendanceOverride ?? self::competitiveAttendance($row);
                $revenue = $stadium->calculateMatchRevenue($attendance);
            } else {
                $revenue = $stadium->calculateMatchRevenue($attendanceOverride ?? 0.45);
            }

            if ($revenue > 0) {
                Yii::$app->db->createCommand(
                    'UPDATE {{%team}} SET budget = budget + :amount, updated_at = :now WHERE id = :teamId',
                    [':amount' => $revenue, ':now' => $now, ':teamId' => (int) $row['home_team_id']]
                )->execute();

                Yii::$app->db->createCommand(
                    'UPDATE {{%stadium}} SET season_revenue = season_revenue + :amount, updated_at = :now WHERE id = :stadiumId',
                    [':amount' => $revenue, ':now' => $now, ':stadiumId' => (int) $stadium->id]
                )->execute();

                TeamTransaction::log(
                    (int) $row['home_team_id'],
                    TeamTransaction::CAT_MATCH_REVENUE,
                    $revenue,
                    Yii::t('app', 'Match revenue vs {team}', ['team' => (string) ($row['away_name'] ?? '?')]),
                    TeamTransaction::WALLET_BUDGET,
                    $now
                );
            }

            self::markCredited((int) $row['id']);
            return $revenue;
        });
    }

    /**
     * @param array<string,mixed> $fixtureRow
     */
    private static function competitiveAttendance(array $fixtureRow): float
    {
        $base = 0.60;
        $competitionId = (int) $fixtureRow['competition_id'];

        $table = Standing::find()
            ->where(['competition_id' => $competitionId])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
                'team_id' => SORT_ASC,
            ])
            ->all();

        $totalTeams = count($table);
        $positionMap = [];
        foreach ($table as $idx => $standing) {
            $positionMap[(int) $standing->team_id] = $idx + 1;
        }

        $homePos = $positionMap[(int) $fixtureRow['home_team_id']] ?? null;
        if ($homePos !== null && $totalTeams > 0) {
            $posRatio = 1 - (($homePos - 1) / max(1, $totalTeams - 1));
            $base += ($posRatio - 0.5) * 0.30;
        }

        $awayPos = $positionMap[(int) $fixtureRow['away_team_id']] ?? null;
        if ($awayPos !== null && $totalTeams > 0) {
            $awayRatio = 1 - (($awayPos - 1) / max(1, $totalTeams - 1));
            $base += ($awayRatio - 0.5) * 0.20;
        }

        $totalRounds = (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%fixture}} WHERE competition_id = :competitionId',
            [':competitionId' => $competitionId]
        )->queryScalar();
        $roundsPlayed = (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%fixture}} WHERE competition_id = :competitionId AND status = :status AND match_date <= :matchDate',
            [
                ':competitionId' => $competitionId,
                ':status' => Fixture::STATUS_FINISHED,
                ':matchDate' => (int) $fixtureRow['match_date'],
            ]
        )->queryScalar();

        if ($totalRounds > 0) {
            $roundProgress = $roundsPlayed / $totalRounds;
            if ($roundProgress <= 0.10) {
                $base += 0.12;
            } elseif ($roundProgress >= 0.90) {
                $base += 0.18;
            }
        }

        // SIP-0289 DEP-09: gates/roof_upgrade/screen_upgrade (home stadium) add a small,
        // capped attendance bonus — see ClubInfrastructure::getTeamBonuses().
        $base += (float) ClubInfrastructure::getTeamBonuses((int) $fixtureRow['home_team_id'])['attendanceBonus'];

        return max(0.10, min(1.0, $base));
    }

    private static function markCredited(int $fixtureId): void
    {
        Yii::$app->db->createCommand(
            'UPDATE {{%fixture}} SET revenue_credited = 1, updated_at = :now WHERE id = :id',
            [':now' => time(), ':id' => $fixtureId]
        )->execute();
    }
}
