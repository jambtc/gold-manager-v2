<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\FixtureController;
use app\models\Fixture;
use app\models\User;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * A youth match has no assistant-coach LLM debrief. Even if a form reaches the request
 * action, it must be refused so no analysis job is ever queued for a youth fixture.
 */
final class PostMatchAnalysisYouthGuardTest extends \Codeception\Test\Unit
{
    private const USER_ID = 99881;
    private const TEAM_ID = 99881;
    private const AWAY_TEAM_ID = 99882;
    private const YOUTH_COMP_ID = 99881;
    private const YOUTH_FIXTURE_ID = 99881;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_test_youth_guard_',
            'password_hash' => 'x', 'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'is_cpu' => 0,
            'name' => '_test_youth_guard_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::AWAY_TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_youth_away_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::YOUTH_COMP_ID, 'name' => '_test_youth_', 'season' => 1,
            'type' => 'youth', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::YOUTH_FIXTURE_ID, 'competition_id' => self::YOUTH_COMP_ID,
            'home_team_id' => self::TEAM_ID, 'away_team_id' => self::AWAY_TEAM_ID,
            'season' => 1, 'match_date' => $now, 'status' => Fixture::STATUS_FINISHED,
            'home_score' => 1, 'away_score' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%match_event}}', ['fixture_id' => self::YOUTH_FIXTURE_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['id' => self::YOUTH_FIXTURE_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::YOUTH_COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::TEAM_ID, self::AWAY_TEAM_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }

    public function testYouthFixtureRequestIsRefused(): void
    {
        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $controller = new FixtureController('fixture', Yii::$app);

        $this->expectException(NotFoundHttpException::class);
        $controller->actionRequestPostMatchAnalysis(self::YOUTH_FIXTURE_ID);
    }

    public function testYouthReplayRedirectsToReport(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $response = (new FixtureController('fixture', Yii::$app))->actionReplay(self::YOUTH_FIXTURE_ID);
        $this->assertInstanceOf(\yii\web\Response::class, $response);
        $this->assertSame(302, $response->statusCode);
        $this->assertSame(\yii\helpers\Url::to(['/fixture/view', 'id' => self::YOUTH_FIXTURE_ID], true), $response->headers->get('Location'));
    }

    public function testYouthReportKeepsCommentaryButHasNoReplayLink(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        Yii::$app->db->createCommand()->insert('match_event', ['fixture_id' => self::YOUTH_FIXTURE_ID,
            'minute' => 90, 'type' => 'full_time', 'team_side' => 'home',
            'detail' => json_encode(['description' => 'Youth final whistle'])])->execute();
        $controller = new FixtureController('fixture', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;
        $html = $controller->actionView(self::YOUTH_FIXTURE_ID);
        $this->assertIsString($html);
        $this->assertStringContainsString('Youth final whistle', $html);
        $this->assertStringNotContainsString('fixture%2Freplay', $html);
        $this->assertStringNotContainsString('fixture/replay', $html);
        // SIP-0319: no post-match analysis either; the banner points at what the page holds.
        $this->assertStringNotContainsString('post-match-analysis', $html);
        $this->assertStringContainsString(Yii::t('app', 'Goals, cards and player ratings are below.'), $html);
    }

    public function testYouthPostMatchAnalysisLinkRedirectsToReport(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new FixtureController('fixture', Yii::$app);
        Yii::$app->controller = $controller;
        $response = $controller->actionPostMatchAnalysis(self::YOUTH_FIXTURE_ID);
        $this->assertInstanceOf(\yii\web\Response::class, $response);
        $this->assertSame(302, $response->statusCode);
        $this->assertSame(\yii\helpers\Url::to(['/fixture/view', 'id' => self::YOUTH_FIXTURE_ID], true), $response->headers->get('Location'));
        $this->assertTrue(Yii::$app->session->hasFlash('info'));
    }

    public function testYouthCalendarOffersReportWithoutReplay(): void
    {
        $fixture = Fixture::findOne(self::YOUTH_FIXTURE_ID);
        $controller = new FixtureController('fixture', Yii::$app);
        $html = Yii::$app->view->renderFile(Yii::getAlias('@app/views/academy/matches.php'), [
            'team' => \app\models\Team::findOne(self::TEAM_ID), 'competition' => $fixture->competition,
            'rounds' => [date('Y-m-d') => [$fixture]], 'currentRound' => 1, 'totalRounds' => 1,
            'currentFixtures' => [$fixture],
        ], $controller);
        $this->assertStringContainsString('fixture%2Fview', $html);
        $this->assertStringNotContainsString('fixture%2Freplay', $html);
        $this->assertStringNotContainsString('fixture/replay', $html);
    }

    public function testSeniorFriendlyReplayRemainsAvailable(): void
    {
        Yii::$app->db->createCommand()->update('competition', ['type' => 'friendly'], ['id' => self::YOUTH_COMP_ID])->execute();
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new class ('fixture', Yii::$app) extends FixtureController {
            public function render($view, $params = []): string
            {
                return $view;
            }
        };
        $this->assertSame('replay', $controller->actionReplay(self::YOUTH_FIXTURE_ID));
    }
}
