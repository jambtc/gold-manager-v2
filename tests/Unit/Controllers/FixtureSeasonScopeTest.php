<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\seeders\FixtureSeeder;
use app\controllers\FixtureController;
use app\models\Competition;
use app\models\Fixture;
use app\models\Team;
use app\models\User;
use Yii;

/**
 * SIP-0250: il calendario deve mostrare solo la stagione corrente della competizione, anche se il
 * rollover riusa lo stesso competition_id conservando le fixture finite delle stagioni precedenti.
 */
final class FixtureSeasonScopeTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995011;
    private const TEAM_ID = 995011;
    private const RIVAL_ID = 995012;
    private const COMP_ID = 995011;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db  = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_test_season_scope_',
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'password_hash' => 'x',
            'auth_key' => 'test-season-scope',
            'telegram_enabled' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        foreach ([
            [self::TEAM_ID, self::USER_ID, '_test_scope_home_', 0],
            [self::RIVAL_ID, null, 'ZZ Old Season Rival', 1],
        ] as [$id, $userId, $name, $cpu]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id,
                'user_id' => $userId,
                'name' => $name,
                'budget' => 1_000_000,
                'is_cpu' => $cpu,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // Competizione di lega alla stagione 2.
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID,
            'name' => '_test_scope_league_',
            'type' => 'league',
            'season' => 2,
            'country_code' => 'IT',
            'tier' => 2,
            'group_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        foreach ([self::TEAM_ID, self::RIVAL_ID] as $tid) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID,
                'team_id' => $tid,
                'points' => 0,
                'played' => 0,
                'won' => 0,
                'drawn' => 0,
                'lost' => 0,
                'goals_for' => 0,
                'goals_against' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        $day = 86400;
        // Stagione 1: 4 giornate finite (storico) — non devono comparire nel calendario.
        for ($i = 1; $i <= 4; $i++) {
            $this->insertFixture($now - (30 - $i) * $day, Fixture::STATUS_FINISHED, 1);
        }
        // Stagione 2: 2 giornate programmate (corrente).
        for ($i = 1; $i <= 2; $i++) {
            $this->insertFixture($now + $i * $day, Fixture::STATUS_SCHEDULED, 2);
        }
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setQueryParams([]);
        $this->cleanup();
    }

    public function testCalendarShowsOnlyCurrentSeason(): void
    {
        $user = User::findIdentity(self::USER_ID);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);

        $controller = new FixtureController('fixture', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex();

        // Con lo scoping: 2 giornate totali (solo stagione 2), non 6 (2+4 fuse).
        $this->assertStringContainsString('1 / 2', $html);
        $this->assertStringNotContainsString('5 / 6', $html);
    }

    public function testHistoricalSeasonCanBeSelected(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        Yii::$app->request->setQueryParams(['season' => 1]);
        $controller = new FixtureController('fixture', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex();

        // SIP-0255: una stagione conclusa apre sull'ultima giornata (4 / 4), non sulla prima.
        $this->assertStringContainsString('4 / 4', $html);
        $this->assertStringNotContainsString('1 / 2', $html);
    }

    public function testSeederStampsCompetitionSeason(): void
    {
        $competition = Competition::findOne(self::COMP_ID);
        $competition->season = 5;
        $competition->save(false);

        Fixture::deleteAll(['competition_id' => self::COMP_ID]);
        $teams = Team::findAll([self::TEAM_ID, self::RIVAL_ID]);
        (new FixtureSeeder())->seed($teams, $competition, time() + 7 * 86400);

        $seasons = Fixture::find()
            ->select('season')
            ->distinct()
            ->where(['competition_id' => self::COMP_ID])
            ->column();

        $this->assertSame([5], array_map('intval', $seasons));
    }

    public function testFixtureModelDefaultsToCompetitionSeason(): void
    {
        $fixture = new Fixture();
        $fixture->competition_id = self::COMP_ID;
        $fixture->home_team_id = self::TEAM_ID;
        $fixture->away_team_id = self::RIVAL_ID;
        $fixture->match_date = time() + 10 * 86400;
        $fixture->status = Fixture::STATUS_SCHEDULED;
        $fixture->language = 'it-IT';

        $this->assertTrue($fixture->save(false));
        $this->assertSame(2, (int) $fixture->season);
    }

    public function testEndedSeasonDefaultsToLastMatchday(): void
    {
        // SIP-0255: concludo la stagione 2 (le 2 giornate programmate diventano giocate).
        Fixture::updateAll(
            ['status' => Fixture::STATUS_FINISHED, 'home_score' => 1, 'away_score' => 0],
            ['competition_id' => self::COMP_ID, 'season' => 2]
        );

        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new FixtureController('fixture', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex();

        // Stagione finita → apre sull'ultima giornata (2 / 2), non sulla prima (1 / 2).
        $this->assertStringContainsString('2 / 2', $html);
        $this->assertStringNotContainsString('1 / 2', $html);
    }

    private function insertFixture(int $matchDate, int $status, int $season): void
    {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::TEAM_ID,
            'away_team_id' => self::RIVAL_ID,
            'match_date' => $matchDate,
            'status' => $status,
            'season' => $season,
            'language' => 'it-IT',
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();
    }

    public function testLiveScoresShareSeasonScopeAndUseAuthoritativeState(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $fixture = Fixture::find()->where(['competition_id' => self::COMP_ID, 'season' => 2])->orderBy('match_date')->one();
        $date = (int) $fixture->match_date;
        $fixture->updateAttributes(['status' => Fixture::STATUS_PLAYING, 'home_score' => 0, 'away_score' => 0]);
        Yii::$app->db->createCommand()->insert('{{%match_state}}', ['fixture_id' => $fixture->id,
            'phase' => 'FIRST_HALF', 'current_minute' => 45, 'added_minute' => 3, 'home_score' => 2, 'away_score' => 1])->execute();
        // Same day, same competition, wrong season must remain outside public snapshot.
        $this->insertFixture($date, Fixture::STATUS_FINISHED, 1);
        Yii::$app->request->setQueryParams(['day' => date('Y-m-d', $date), 'competition_id' => self::COMP_ID + 1]);
        $controller = new FixtureController('fixture', Yii::$app);
        $snapshot = $controller->actionMatchdayScores();
        $this->assertCount(1, $snapshot['fixtures']);
        $score = $snapshot['fixtures'][0];
        $this->assertSame((int) $fixture->id, $score['id']);
        $this->assertSame(2, $score['home_score']);
        $this->assertSame("45+3'", $score['clock']);
        $this->assertSame(\yii\helpers\Url::to(['/fixture/live', 'id' => $fixture->id]), $score['url']);
        $this->assertArrayNotHasKey('pending_home_actions', $score);
        $this->assertArrayNotHasKey('kit_snapshot', $score);
        $this->assertSame('no-store', Yii::$app->response->headers->get('Cache-Control'));
        Yii::$app->db->createCommand()->update('{{%match_state}}', ['phase' => 'HALF_TIME'], ['fixture_id' => $fixture->id])->execute();
        $this->assertSame('HALF TIME', $controller->actionMatchdayScores()['fixtures'][0]['clock']);
        $fixture->updateAttributes(['status' => Fixture::STATUS_FINISHED, 'home_score' => 3, 'away_score' => 1,
            'home_penalties' => 5, 'away_penalties' => 4]);
        $ended = $controller->actionMatchdayScores()['fixtures'][0];
        $this->assertSame(3, $ended['home_score'], 'Finished fixture score overrides stale state');
        $this->assertSame('', $ended['clock']);
        $this->assertSame('Penalties 5-4', $ended['penalties']);
        $this->assertSame(\yii\helpers\Url::to(['/fixture/view', 'id' => $fixture->id]), $ended['url']);
    }

    public function testLiveScoresRejectInvalidDayAndMissingIdentity(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new FixtureController('fixture', Yii::$app);
        foreach (['2026-02-30', '2026-1-01', ['2026-10-14'], "2026-10-14' OR 1=1"] as $day) {
            Yii::$app->request->setQueryParams(['day' => $day]);
            try {
                $controller->actionMatchdayScores();
                $this->fail('Invalid day accepted');
            } catch (\yii\web\BadRequestHttpException) {
                $this->assertTrue(true);
            }
        }
        Yii::$app->user->logout();
        Yii::$app->request->setQueryParams(['day' => '2026-10-14']);
        $this->expectException(\yii\web\ForbiddenHttpException::class);
        $controller->actionMatchdayScores();
    }

    public function testLiveScoresNeverExposeOtherLeagues(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $fixture = Fixture::find()->where(['competition_id' => self::COMP_ID, 'season' => 2])->orderBy('match_date')->one();
        Yii::$app->request->setQueryParams(['day' => date('Y-m-d', (int) $fixture->match_date)]);
        Yii::$app->db->createCommand()->delete('{{%standing}}', ['team_id' => self::TEAM_ID])->execute();
        $this->assertSame([], (new FixtureController('fixture', Yii::$app))->actionMatchdayScores()['fixtures']);
        $user = User::findIdentity(self::USER_ID);
        $user->role = User::ROLE_ADMIN;
        Yii::$app->user->setIdentity($user);
        $this->assertNotEmpty((new FixtureController('fixture', Yii::$app))->actionMatchdayScores()['fixtures']);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::TEAM_ID, self::RIVAL_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
