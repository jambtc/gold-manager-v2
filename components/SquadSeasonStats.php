<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/**
 * League goals and assists of a squad in one season.
 *
 * Issue #87: league competitions are reused across seasons (competition.season moves to the
 * current one), so the season must come from the fixture, never from the competition:
 * filtering on competition.season counted every past season of the same league.
 */
final class SquadSeasonStats
{
    /** @return array<int,array{goals:int,assists:int}> player id => totals */
    public static function goalsAssists(int $teamId, int $season): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT ps.player_id,
                    COALESCE(SUM(ps.goals), 0) AS goals,
                    COALESCE(SUM(ps.assists), 0) AS assists
             FROM {{%player_stat}} ps
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE ps.team_id = :teamId AND c.type = "league" AND f.season = :season
             GROUP BY ps.player_id',
            [':teamId' => $teamId, ':season' => $season]
        )->queryAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['player_id']] = [
                'goals' => (int) $row['goals'],
                'assists' => (int) $row['assists'],
            ];
        }

        return $out;
    }
}
