<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CupCompetitionService;
use app\components\CupAdminFastForwardService;
use app\models\Competition;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\Standing;
use app\models\Team;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

final class CupCompetitionLifecycleTest extends Unit
{
    private const SOURCE_COMPETITION = 99701;
    private const TEAM_IDS = [99701, 99702, 99703];
    private const COUNTRY = 'XZ';
    private const SEASON = 999;
    private const SOURCE_FIXTURE = 99709;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach (self::TEAM_IDS as $teamId) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId,
                'name' => '_cup_test_' . $teamId,
                'budget' => 0,
                'academy_budget' => 0,
                'is_cpu' => 1,
                'country_code' => self::COUNTRY,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::SOURCE_COMPETITION,
            'name' => '_cup_source_',
            'type' => Competition::TYPE_LEAGUE,
            'season' => self::SEASON,
            'tier' => Competition::TIER_A,
            'group_number' => 1,
            'country_code' => self::COUNTRY,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        foreach (self::TEAM_IDS as $teamId) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::SOURCE_COMPETITION,
                'team_id' => $teamId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::SOURCE_FIXTURE,
            'competition_id' => self::SOURCE_COMPETITION,
            'home_team_id' => self::TEAM_IDS[0],
            'away_team_id' => self::TEAM_IDS[1],
            'season' => self::SEASON,
            'match_date' => $now + 86400,
            'status' => Fixture::STATUS_SCHEDULED,
            'language' => 'en-US',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testByeAdvanceShootoutAndPrizeAreIdempotent(): void
    {
        $participants = [];
        foreach (self::TEAM_IDS as $index => $teamId) {
            $participants[] = [
                'team_id' => $teamId,
                'source_competition_id' => self::SOURCE_COMPETITION,
                'qualification_rank' => $index + 1,
            ];
        }

        $create = new ReflectionMethod(CupCompetitionService::class, 'createTournament');
        self::assertTrue($create->invoke(null, CupTournament::SCOPE_NATIONAL, self::COUNTRY, self::SEASON, $participants));

        $cup = CupTournament::findOne([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => self::COUNTRY,
            'season' => self::SEASON,
        ]);
        self::assertNotNull($cup);
        self::assertSame(2, (int) $cup->total_rounds);

        $firstRound = CupTie::find()->where(['cup_id' => (int) $cup->id, 'round_no' => 1])->all();
        self::assertCount(2, $firstRound);
        self::assertSame(1, (int) CupTie::find()->where(['cup_id' => (int) $cup->id, 'status' => CupTie::STATUS_BYE])->count());

        $semi = Fixture::find()->where(['competition_id' => (int) $cup->competition_id])->one();
        self::assertNotNull($semi);
        $semi->status = Fixture::STATUS_FINISHED;
        $semi->home_score = 2;
        $semi->away_score = 1;
        $semi->save(false, ['status', 'home_score', 'away_score', 'updated_at']);

        $advance = CupCompetitionService::processTournament($cup);
        self::assertSame(1, $advance['ties']);
        $cup->refresh();
        self::assertSame(2, (int) $cup->current_round);

        $finalTie = CupTie::findOne(['cup_id' => (int) $cup->id, 'round_no' => 2]);
        self::assertNotNull($finalTie);
        $final = $finalTie->fixture;
        self::assertNotNull($final);
        $final->status = Fixture::STATUS_FINISHED;
        $final->home_score = 1;
        $final->away_score = 1;
        $final->home_penalties = 4;
        $final->away_penalties = 5;
        $final->save(false, ['status', 'home_score', 'away_score', 'home_penalties', 'away_penalties', 'updated_at']);

        $finish = CupCompetitionService::processTournament($cup);
        self::assertTrue($finish['completed']);
        $cup->refresh();
        self::assertSame(CupTournament::STATUS_COMPLETED, $cup->status);
        self::assertSame((int) $final->away_team_id, (int) $cup->winner_team_id);
        self::assertSame(1, (int) \app\models\CompetitionHonour::find()->where([
            'source_kind' => $cup->scope, 'source_id' => $cup->id, 'season' => $cup->season,
        ])->count());
        self::assertSame(2, (int) TeamTransaction::find()->where([
            'team_id' => self::TEAM_IDS,
            'category' => TeamTransaction::CAT_CUP_PRIZE,
        ])->count());

        CupCompetitionService::processTournament($cup);
        self::assertSame(2, (int) TeamTransaction::find()->where([
            'team_id' => self::TEAM_IDS,
            'category' => TeamTransaction::CAT_CUP_PRIZE,
        ])->count());
    }

    public function testCupCreationGateOnlyAcceptsSynchronizedPreSeasonLeagues(): void
    {
        $gate = new ReflectionMethod(CupCompetitionService::class, 'leaguesReadyForCupCreation');
        $league = Competition::findOne(self::SOURCE_COMPETITION);
        self::assertNotNull($league);
        self::assertTrue($gate->invoke(null, [$league]));

        // SIP-0295: the cup must now be able to start mid-season (no longer gated on
        // zero games played) so its final can be anchored to the league's last matchday;
        // the timing gate moved to timeToOpenRound1()/ensureNationalCups().
        Standing::updateAll(['played' => 1], ['competition_id' => self::SOURCE_COMPETITION]);
        self::assertTrue($gate->invoke(null, [$league]), 'a league mid-season must still be allowed to create a cup');

        Standing::updateAll(['played' => 0], ['competition_id' => self::SOURCE_COMPETITION]);
        $differentSeason = new Competition([
            'id' => self::SOURCE_COMPETITION + 1,
            'season' => self::SEASON + 1,
        ]);
        self::assertFalse($gate->invoke(null, [$league, $differentSeason]), 'partial rollover must not create an incomplete cup');

        Fixture::updateAll(['status' => Fixture::STATUS_FINISHED], ['id' => self::SOURCE_FIXTURE]);
        self::assertFalse($gate->invoke(null, [$league]), 'new scheduled calendar must exist before cup creation');
    }

    public function testTimeToOpenRound1BoundaryIsInclusive(): void
    {
        $method = new ReflectionMethod(CupCompetitionService::class, 'timeToOpenRound1');
        $now = time();

        self::assertFalse($method->invoke(null, $now + 14 * 86400 + 1, 2), 'one second too early must not open round 1');
        self::assertTrue($method->invoke(null, $now + 14 * 86400, 2), 'exactly total_rounds weeks out must open round 1');
        self::assertTrue($method->invoke(null, $now - 1, 2), 'a target already in the past must still allow opening');
    }

    public function testNationalFinalTargetDateLandsAfterLeagueEndOnConfiguredWeekday(): void
    {
        $method = new ReflectionMethod(CupCompetitionService::class, 'nationalFinalTargetDate');
        $leagueEnd = (int) Fixture::findOne(self::SOURCE_FIXTURE)->match_date;

        $target = $method->invoke(null, self::COUNTRY, self::SEASON);

        self::assertNotNull($target);
        self::assertGreaterThan($leagueEnd, $target, 'the national final target must land after the league\'s last matchday');
        $weekday = (int) (new \DateTimeImmutable('@' . $target))->setTimezone(new \DateTimeZone('Europe/Rome'))->format('N');
        self::assertSame(1, $weekday, 'default GM_NATIONAL_CUP_DOW is Monday (ISO weekday 1)');
    }

    public function testExpectedOpenDateFollowsTheCreationRule(): void
    {
        // Issue #81: final target minus one week per round, the same rule ensureNationalCups() uses.
        $target = (new ReflectionMethod(CupCompetitionService::class, 'nationalFinalTargetDate'))
            ->invoke(null, self::COUNTRY, self::SEASON);
        $participants = count((new ReflectionMethod(CupCompetitionService::class, 'nationalParticipants'))
            ->invoke(null, self::COUNTRY, self::SEASON));
        self::assertNotNull($target);
        self::assertGreaterThanOrEqual(2, $participants);

        self::assertSame(
            $target - CupCompetitionService::totalRounds($participants) * 7 * 86400,
            CupCompetitionService::expectedOpenDate(CupTournament::SCOPE_NATIONAL, self::COUNTRY, self::SEASON)
        );
    }

    public function testExpectedOpenDateIsNullOnceTheCupExists(): void
    {
        // The league's last matchday is tomorrow, so the cup opens right away.
        self::assertSame(1, (new ReflectionMethod(CupCompetitionService::class, 'ensureNationalCups'))->invoke(null));

        self::assertNull(CupCompetitionService::expectedOpenDate(CupTournament::SCOPE_NATIONAL, self::COUNTRY, self::SEASON));
    }

    public function testNationalCupOpensOnlyOnceItsTimeToReachTheFinalOnScheduleAndRound1LandsOnOrAfterNow(): void
    {
        $farFixtureId = self::SOURCE_FIXTURE + 1000;
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'id' => $farFixtureId,
            'competition_id' => self::SOURCE_COMPETITION,
            'home_team_id' => self::TEAM_IDS[0],
            'away_team_id' => self::TEAM_IDS[2],
            'season' => self::SEASON,
            'match_date' => $now + 120 * 86400,
            'status' => Fixture::STATUS_SCHEDULED,
            'language' => 'en-US',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        try {
            $ensure = new ReflectionMethod(CupCompetitionService::class, 'ensureNationalCups');

            // League ends in 120 days; 3 participants need 2 rounds (14 days of backward
            // slack) — nowhere near time to open round 1 yet.
            self::assertSame(0, $ensure->invoke(null), 'a national cup must not open 120 days before the league ends');
            self::assertNull(CupTournament::findOne([
                'scope' => CupTournament::SCOPE_NATIONAL, 'country_code' => self::COUNTRY, 'season' => self::SEASON,
            ]));

            // Move the league's last matchday close enough that round 1 must start now.
            Fixture::updateAll(['match_date' => $now + 86400], ['id' => $farFixtureId]);

            self::assertSame(1, $ensure->invoke(null), 'the cup must open once round 1 needs to start to hit the final on time');
            $cup = CupTournament::findOne([
                'scope' => CupTournament::SCOPE_NATIONAL, 'country_code' => self::COUNTRY, 'season' => self::SEASON,
            ]);
            self::assertNotNull($cup);
            $round1Fixture = Fixture::find()->where(['competition_id' => (int) $cup->competition_id])->one();
            self::assertNotNull($round1Fixture);
            self::assertGreaterThanOrEqual($now, (int) $round1Fixture->match_date, 'round 1 must never be scheduled in the past');
        } finally {
            Fixture::deleteAll(['id' => $farFixtureId]);
        }
    }

    public function testAdminFastForwardCompletesEveryRemainingRound(): void
    {
        Fixture::updateAll([
            'status' => Fixture::STATUS_FINISHED,
            'season' => self::SEASON,
            'home_score' => 0,
            'away_score' => 0,
        ], ['id' => self::SOURCE_FIXTURE]);
        $participants = [];
        foreach (self::TEAM_IDS as $index => $teamId) {
            $participants[] = [
                'team_id' => $teamId,
                'source_competition_id' => self::SOURCE_COMPETITION,
                'qualification_rank' => $index + 1,
            ];
        }
        $create = new ReflectionMethod(CupCompetitionService::class, 'createTournament');
        self::assertTrue($create->invoke(null, CupTournament::SCOPE_NATIONAL, self::COUNTRY, self::SEASON, $participants));
        $cup = CupTournament::findOne([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => self::COUNTRY,
            'season' => self::SEASON,
        ]);

        $result = CupAdminFastForwardService::complete((int) $cup->id);
        $cup->refresh();

        self::assertTrue($result['completed']);
        self::assertSame(2, $result['rounds']);
        self::assertSame(2, $result['matches']);
        self::assertSame(CupTournament::STATUS_COMPLETED, $cup->status);
        self::assertNotNull($cup->winner_team_id);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $cups = CupTournament::find()->where([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => self::COUNTRY,
            'season' => self::SEASON,
        ])->all();
        foreach ($cups as $cup) {
            $competitionId = (int) $cup->competition_id;
            $cup->delete();
            Fixture::deleteAll(['competition_id' => $competitionId]);
            Competition::deleteAll(['id' => $competitionId]);
        }
        TeamTransaction::deleteAll(['team_id' => self::TEAM_IDS]);
        Fixture::deleteAll(['id' => self::SOURCE_FIXTURE]);
        Standing::deleteAll(['competition_id' => self::SOURCE_COMPETITION]);
        Competition::deleteAll(['id' => self::SOURCE_COMPETITION]);
        Team::deleteAll(['id' => self::TEAM_IDS]);
    }
}
