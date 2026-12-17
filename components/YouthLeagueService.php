<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\Formation;
use app\models\Standing;
use app\models\Team;
use Yii;

final class YouthLeagueService
{
    public function ensureForTeam(Team $team): ?Competition
    {
        $senior = $this->findSeniorCompetition((int) $team->id);
        if (!$senior) {
            return null;
        }

        return $this->ensureYouthCompetition($senior);
    }

    public function getOrCreateForTeam(Team $team): ?Competition
    {
        return $this->ensureForTeam($team);
    }

    public function ensureYouthCompetition(Competition $senior): Competition
    {
        $competition = $this->findYouthCompetition($senior);
        $seniorIds = Standing::find()->select('team_id')->where(['competition_id' => $senior->id])->column();
        $moving = PromotionRelegationService::wasApplied($senior->country_code, (int) $senior->season);
        if ($moving || count($seniorIds) > LeagueIntegrity::SIZE) {
            return $competition ?? throw new \RuntimeException('Youth league cannot be created during division changes.');
        }
        if (!$competition) {
            $competition = new Competition();
            $competition->name = $this->youthCompetitionName($senior);
            $competition->season = (int) $senior->season;
            $competition->type = 'youth';
            $competition->tier = (int) $senior->tier;
            $competition->group_number = (int) $senior->group_number;
            $competition->country_code = (string) $senior->country_code;
            $competition->save(false);
        }

        // Never merge a new senior roster into an incompatible youth table.
        $youthIds = Standing::find()->select('team_id')->where(['competition_id' => $competition->id])->column();
        if (array_diff($youthIds, $seniorIds)) {
            return $competition;
        }
        $this->syncStandings($senior, $competition);
        $this->syncFixtures($senior, $competition);
        $this->syncYouthFormations($competition);

        return $competition;
    }

    public function findSeniorCompetition(int $teamId): ?Competition
    {
        $row = Competition::find()
            ->alias('c')
            ->innerJoin(Standing::tableName() . ' s', 's.competition_id = c.id')
            ->where(['s.team_id' => $teamId, 'c.type' => 'league'])
            ->orderBy(['c.season' => SORT_DESC, 'c.id' => SORT_DESC])
            ->one();

        return $row instanceof Competition ? $row : null;
    }

    public function findYouthCompetition(Competition $senior): ?Competition
    {
        return Competition::findOne([
            'type' => 'youth',
            'season' => (int) $senior->season,
            'tier' => (int) $senior->tier,
            'group_number' => (int) $senior->group_number,
            'country_code' => (string) $senior->country_code,
        ]);
    }

    public function youthCompetitionName(Competition $senior): string
    {
        $base = (string) $senior->name;
        $suffix = Yii::t('app', 'Primavera');
        return str_contains($base, $suffix) ? $base : ($base . ' - ' . $suffix);
    }

    private function syncStandings(Competition $senior, Competition $youth): void
    {
        $seniorStandings = Standing::find()
            ->where(['competition_id' => (int) $senior->id])
            ->orderBy(['team_id' => SORT_ASC])
            ->all();

        foreach ($seniorStandings as $standing) {
            $existing = Standing::findOne([
                'competition_id' => (int) $youth->id,
                'team_id' => (int) $standing->team_id,
            ]);
            if ($existing) {
                continue;
            }

            $copy = new Standing();
            $copy->competition_id = (int) $youth->id;
            $copy->team_id = (int) $standing->team_id;
            $copy->points = 0;
            $copy->played = 0;
            $copy->won = 0;
            $copy->drawn = 0;
            $copy->lost = 0;
            $copy->goals_for = 0;
            $copy->goals_against = 0;
            $copy->penalties_for = 0;
            $copy->penalties_against = 0;
            $copy->clean_sheets = 0;
            $copy->biggest_win_home = 0;
            $copy->biggest_win_away = 0;
            $copy->save(false);
        }
    }

    private function syncFixtures(Competition $senior, Competition $youth): void
    {
        $fixtures = Fixture::find()
            ->where([
                'competition_id' => (int) $senior->id,
                'season' => (int) $senior->season,
            ])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        foreach ($fixtures as $fixture) {
            $youthMatchDate = FixtureScheduleHelper::normalizeKickoff((int) $fixture->match_date, true);

            // SIP-0234: a team may play at most ONE youth match per day-slot. Skip if EITHER
            // team is already booked that day. This prevents the exact-instant double-booking
            // that arises when the mirrored senior calendar has a team twice on the same day
            // (e.g. dev time-travel compression) — both copies would normalise to the same
            // youth kickoff. It also subsumes the old exact-pairing dedup on re-sync.
            [$dayStart, $dayEnd] = FixtureScheduleHelper::italianDayBounds($youthMatchDate);
            if (self::slotHasEitherTeam((int) $youth->id, (int) $fixture->home_team_id, (int) $fixture->away_team_id, $dayStart, $dayEnd)) {
                continue;
            }

            $youthFixture = new Fixture();
            $youthFixture->competition_id = (int) $youth->id;
            $youthFixture->home_team_id = (int) $fixture->home_team_id;
            $youthFixture->away_team_id = (int) $fixture->away_team_id;
            $youthFixture->match_date = $youthMatchDate;
            $youthFixture->home_score = null;
            $youthFixture->away_score = null;
            $youthFixture->status = Fixture::STATUS_SCHEDULED;
            // SIP-0250: la lega youth mirrora la stagione della lega senior.
            $youthFixture->season = ((int) $youth->season) ?: null;
            $youthFixture->language = (string) ($fixture->language ?: 'it-IT');
            $youthFixture->save(false);
        }
    }

    /**
     * SIP-0234: true if either team already has a youth fixture in this competition within the
     * given day bounds — i.e. booking a match here would double-book one of them.
     */
    public static function slotHasEitherTeam(int $competitionId, int $homeId, int $awayId, int $dayStart, int $dayEnd): bool
    {
        return Fixture::find()
            ->where(['competition_id' => $competitionId])
            ->andWhere(['between', 'match_date', $dayStart, $dayEnd])
            ->andWhere([
                'or',
                ['home_team_id' => $homeId],
                ['away_team_id' => $homeId],
                ['home_team_id' => $awayId],
                ['away_team_id' => $awayId],
            ])
            ->exists();
    }

    private function syncYouthFormations(Competition $youth): void
    {
        $teamIds = Standing::find()
            ->select('team_id')
            ->where(['competition_id' => (int) $youth->id])
            ->column();

        foreach ($teamIds as $teamId) {
            $teamId = (int) $teamId;
            YouthAcademyService::ensureSeeded($teamId, 16);
            $team = Team::findOne($teamId);
            if (!$team) {
                continue;
            }

            $formation = Formation::findOne(['team_id' => $teamId, 'is_youth' => 1]);
            if (!$formation) {
                $formation = new Formation();
                $formation->team_id = $teamId;
                $formation->name = 'Youth Auto 4-4-2';
                $formation->is_active = false;
                $formation->is_youth = 1;
                $formation->tactic = 'balanced';
                $formation->marking = 'zone';
                $formation->offside_trap = 1;
                $formation->trained_tactic = null;
                $formation->effort_level = 50;
                $formation->save(false);
            }

            // Primavera mirrors the first team's tactic/formation/effort.
            $seniorFormation = Formation::activeForTeam((int) $teamId);
            $module = $seniorFormation ? FormationAutoHelper::detectModule($seniorFormation) : '4-4-2';
            $tactic = (string) ($seniorFormation->tactic ?? 'balanced');
            $marking = (string) ($seniorFormation->marking ?? 'zone');
            $offsideTrap = (int) ($seniorFormation->offside_trap ?? 1);
            $trainedTactic = (string) ($seniorFormation->trained_tactic ?? '');
            $effortLevel = (int) ($seniorFormation->effort_level ?? 50);

            if ((int) $formation->effort_level !== $effortLevel) {
                $formation->effort_level = $effortLevel;
                $formation->save(false, ['effort_level']);
            }

            (new FormationAutoHelper())->autoAssign(
                $formation,
                $team,
                $module,
                $tactic,
                $marking,
                $offsideTrap,
                $trainedTactic,
                true
            );
        }
    }
}
