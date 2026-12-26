<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\Standing;
use yii\db\Expression;

/**
 * SIP-0209 #13: reusable league-standings builder (position, points, last-5 form).
 * Shared by the standings page and the opponent-analysis header to avoid duplicating
 * the ranking + form logic.
 */
final class StandingsHelper
{
    // team_id is the last, deterministic tie-break: without it fully tied rows (e.g. every team
    // on 0 points before kickoff) came back in arbitrary order and pages disagreed (issue #75).
    private const OFFICIAL_ORDER = 'points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC';

    /** Canonical order shared by every league-table UI. */
    public static function orderExpression(): Expression
    {
        return new Expression(self::OFFICIAL_ORDER);
    }

    /**
     * SIP-0217 Fase C (§10): rank of a single team in its competition.
     *
     * Uses the SAME strict tuple order as the table — (points, goal diff, goals_for) DESC —
     * but with **standard competition-rank tie handling**: teams EXACTLY tied on all three
     * share the same position. This is intentionally distinct from rankedWithForm(), which
     * numbers rows sequentially (1..N) for the full-table display; do not swap one for the
     * other. Returns 0 if the team has no standing row.
     */
    public static function rankOf(int $competitionId, int $teamId): int
    {
        $standing = Standing::findOne(['competition_id' => $competitionId, 'team_id' => $teamId]);

        return $standing !== null ? self::rankOfStanding($standing) : 0;
    }

    /**
     * Same as rankOf() but for a Standing already loaded (avoids a re-query).
     */
    public static function rankOfStanding(Standing $standing): int
    {
        $goalDiff = (int) $standing->goals_for - (int) $standing->goals_against;

        return 1 + (int) Standing::find()
            ->where(['competition_id' => $standing->competition_id])
            ->andWhere(
                '(points, (goals_for - goals_against), goals_for) > (:points, :goalDiff, :goalsFor)',
                [':points' => (int) $standing->points, ':goalDiff' => $goalDiff, ':goalsFor' => (int) $standing->goals_for]
            )
            ->count();
    }

    /**
     * Issue #75: the row number a team has in the league table, for display. Uses the full
     * table order (including the team_id tie-break), so the dashboard, the public profile and
     * the standings page always show the same number. Null before the competition has a
     * played match: a position at 0 games is meaningless.
     */
    public static function tablePosition(Standing $standing): ?int
    {
        $competitionId = (int) $standing->competition_id;
        if (!self::competitionStarted($competitionId)) {
            return null;
        }
        $points = (int) $standing->points;
        $goalDiff = (int) $standing->goals_for - (int) $standing->goals_against;
        $goalsFor = (int) $standing->goals_for;

        return 1 + (int) Standing::find()
            ->where(['competition_id' => $competitionId])
            ->andWhere(
                '(points, (goals_for - goals_against), goals_for) > (:points, :goalDiff, :goalsFor)'
                . ' OR ((points, (goals_for - goals_against), goals_for) = (:points, :goalDiff, :goalsFor) AND team_id < :teamId)',
                [':points' => $points, ':goalDiff' => $goalDiff, ':goalsFor' => $goalsFor, ':teamId' => (int) $standing->team_id]
            )
            ->count();
    }

    /** Issue #75: true once at least one team of the competition has played a match. */
    public static function competitionStarted(int $competitionId): bool
    {
        return $competitionId > 0 && Standing::find()
            ->where(['competition_id' => $competitionId])
            ->andWhere(['>', 'played', 0])
            ->exists();
    }

    /**
     * Issue #75: same check on rows already loaded (live Standing or StandingArchive).
     *
     * @param iterable<object> $rows
     */
    public static function rowsStarted(iterable $rows): bool
    {
        foreach ($rows as $row) {
            if ((int) ($row->played ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ranked standings for a competition with derived position and last-5 form.
     *
     * @return list<array{team_id:int,name:string,position:int,points:int,played:int,
     *   won:int,drawn:int,lost:int,goals_for:int,goals_against:int,gd:int,form:list<string>}>
     */
    public static function rankedWithForm(int $competitionId): array
    {
        if ($competitionId <= 0) {
            return [];
        }

        $rows = Standing::find()
            ->where(['competition_id' => $competitionId])
            ->with('team')
            ->orderBy(self::orderExpression())
            ->all();

        $out = [];
        $pos = 0;
        foreach ($rows as $s) {
            $pos++;
            $teamId = (int) $s->team_id;
            $out[] = [
                'team_id'       => $teamId,
                'name'          => (string) ($s->team->name ?? ('#' . $teamId)),
                'position'      => $pos,
                'points'        => (int) $s->points,
                'played'        => (int) $s->played,
                'won'           => (int) $s->won,
                'drawn'         => (int) $s->drawn,
                'lost'          => (int) $s->lost,
                'goals_for'     => (int) $s->goals_for,
                'goals_against' => (int) $s->goals_against,
                'gd'            => (int) $s->goals_for - (int) $s->goals_against,
                'form'          => self::lastFiveForm($competitionId, $teamId),
            ];
        }

        return $out;
    }

    /**
     * Last-5 results (oldest→newest) for a team in a competition, as 'W'|'D'|'L'.
     *
     * @return list<string>
     */
    public static function lastFiveForm(int $competitionId, int $teamId): array
    {
        $fixtures = Fixture::find()
            ->where(['competition_id' => $competitionId, 'status' => Fixture::STATUS_FINISHED])
            ->andWhere(['or', ['home_team_id' => $teamId], ['away_team_id' => $teamId]])
            ->orderBy(['match_date' => SORT_DESC])
            ->limit(5)
            ->all();

        $form = [];
        foreach ($fixtures as $f) {
            $isHome = (int) $f->home_team_id === $teamId;
            $gf = $isHome ? (int) $f->home_score : (int) $f->away_score;
            $ga = $isHome ? (int) $f->away_score : (int) $f->home_score;
            $form[] = $gf > $ga ? 'W' : ($gf === $ga ? 'D' : 'L');
        }

        return array_reverse($form);
    }
}
