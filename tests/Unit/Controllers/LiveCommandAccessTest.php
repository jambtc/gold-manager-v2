<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\LiveActionController;
use app\models\MatchCommand;
use app\models\MatchState;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\web\HttpException;

final class LiveCommandAccessTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_fixtureId;
    private int $_teamId;
    private mixed $_identity;
    private mixed $_method;
    private bool $_csrf;
    private mixed $_cache;
    private ?string $_path;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_csrf = Yii::$app->request->enableCsrfValidation;
        $this->_cache = Yii::$app->cache;
        $pathProperty = new \ReflectionProperty(\yii\web\Request::class, '_pathInfo');
        $this->_path = $pathProperty->getValue(Yii::$app->request);
        Yii::$app->request->setPathInfo('live-action/test');
        Yii::$app->set('cache', new \yii\caching\ArrayCache());
        Yii::$app->request->enableCsrfValidation = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', ['username' => 'live-access-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused', 'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $teams = [];
        for ($i = 0; $i < 3; $i++) {
            $db->createCommand()->insert('{{%team}}', ['name' => 'Live access ' . bin2hex(random_bytes(6)), 'user_id' => $i === 0 ? $userId : null, 'is_cpu' => $i === 0 ? 0 : 1, 'budget' => 0, 'created_at' => $now, 'updated_at' => $now])->execute();
            $teams[] = (int) $db->getLastInsertID();
        }
        $this->_teamId = $teams[0];
        $db->createCommand()->insert('{{%competition}}', ['name' => 'Live access', 'type' => 'friendly', 'season' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
        $competitionId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%fixture}}', ['competition_id' => $competitionId, 'home_team_id' => $teams[1], 'away_team_id' => $teams[2], 'match_date' => $now + 86400, 'status' => 0, 'season' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
        $this->_fixtureId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%match_state}}', ['fixture_id' => $this->_fixtureId, 'phase' => 'first_half', 'current_minute' => 10, 'home_effort_level' => 50, 'away_effort_level' => 50])->execute();
        $this->setPost();
        Yii::$app->response->clear();
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->request->enableCsrfValidation = $this->_csrf;
        Yii::$app->request->setBodyParams([]);
        Yii::$app->request->setPathInfo($this->_path);
        Yii::$app->set('cache', $this->_cache);
        if ($this->_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->_method;
        }
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    private function setPost(bool $csrf = true): void
    {
        $body = ['tactic' => 'offensive', 'effort_level' => 75];
        if ($csrf) {
            $body[Yii::$app->request->csrfParam] = Yii::$app->request->getCsrfToken();
        }
        Yii::$app->request->setBodyParams($body);
    }

    private function runRejected(string $action, int $expected): void
    {
        $before = MatchState::findOne(['fixture_id' => $this->_fixtureId])->attributes;
        try {
            (new LiveActionController('live-action', Yii::$app))->runAction($action, ['fixtureId' => $this->_fixtureId]);
            $this->fail('Request must be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($expected, $error->statusCode);
        }
        $this->assertSame($before, MatchState::findOne(['fixture_id' => $this->_fixtureId])->attributes);
        $this->assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $this->_fixtureId])->count());
    }

    /** @dataProvider actionProvider */
    public function testSpectatorCannotControlForeignFixture(string $action): void
    {
        $this->runRejected($action, 403);
    }

    public static function actionProvider(): array
    {
        return [['tactic'], ['effort'], ['substitution']];
    }

    public function testDeniedTacticDoesNotConsumeIdempotencyKey(): void
    {
        $this->runRejected('tactic', 403);
        $this->assertTrue(\app\components\MultiplayerSyncService::ensureOnce('live.tactic.' . $this->_fixtureId, 3));
    }

    /** @dataProvider preKickoffProvider */
    public function testPreKickoffEffortHonorsFixtureOwnership(bool $ownsFixture): void
    {
        $formation = new \app\models\Formation(['team_id' => $this->_teamId, 'name' => 'Live access test', 'tactic' => 'balanced', 'is_active' => 1, 'effort_level' => 50]);
        $this->assertTrue($formation->save(false));
        MatchState::deleteAll(['fixture_id' => $this->_fixtureId]);
        if ($ownsFixture) {
            Yii::$app->db->createCommand()->update('{{%fixture}}', ['home_team_id' => $this->_teamId], ['id' => $this->_fixtureId])->execute();
            $response = (new LiveActionController('live-action', Yii::$app))->runAction('effort', ['fixtureId' => $this->_fixtureId]);
            $this->assertTrue($response->data['success']);
        } else {
            try {
                (new LiveActionController('live-action', Yii::$app))->runAction('effort', ['fixtureId' => $this->_fixtureId]);
                $this->fail('Foreign pre-kickoff request must be rejected.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->statusCode);
            }
        }
        $formation->refresh();
        $this->assertSame($ownsFixture ? 75 : 50, (int) $formation->effort_level);
        $this->assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $this->_fixtureId])->count());
    }

    public static function preKickoffProvider(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider mutationProvider */
    public function testMutationsRequirePost(string $action): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->runRejected($action, 405);
    }

    /** @dataProvider mutationProvider */
    public function testMutationsRequireCsrf(string $action): void
    {
        $this->setPost(false);
        $this->runRejected($action, 400);
    }

    public static function mutationProvider(): array
    {
        return [['tactic'], ['effort']];
    }

    /** @dataProvider accountProvider */
    public function testInactiveOrUnknownAccountCannotControlMatch(string $action, string $role, string $status): void
    {
        Yii::$app->db->createCommand()->update('{{%fixture}}', ['home_team_id' => $this->_teamId], ['id' => $this->_fixtureId])->execute();
        $identity = Yii::$app->user->identity;
        $this->assertInstanceOf(User::class, $identity);
        $identity->role = $role;
        $identity->status = $status;
        $this->runRejected($action, 403);
    }

    public static function accountProvider(): array
    {
        $cases = [];
        foreach (['tactic', 'effort'] as $action) {
            foreach ([['manager', 'banned'], ['manager', 'pending'], ['unknown', 'active']] as [$role, $status]) {
                $cases[] = [$action, $role, $status];
            }
        }
        return $cases;
    }

    /** @dataProvider mutationProvider */
    public function testMissingFixtureCannotQueueCommand(string $action): void
    {
        $original = $this->_fixtureId;
        $this->_fixtureId = 2147483647;
        try {
            (new LiveActionController('live-action', Yii::$app))->runAction($action, ['fixtureId' => $this->_fixtureId]);
            $this->fail('Missing fixture must be rejected.');
        } catch (HttpException $error) {
            $this->assertSame(400, $error->statusCode);
        } finally {
            $this->_fixtureId = $original;
        }
        $this->assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $original])->count());
    }

    /** @dataProvider ownerProvider */
    public function testOwnerControlsOnlyTheirSide(string $action, string $side): void
    {
        Yii::$app->db->createCommand()->update('{{%fixture}}', [$side . '_team_id' => $this->_teamId], ['id' => $this->_fixtureId])->execute();
        $response = (new LiveActionController('live-action', Yii::$app))->runAction($action, ['fixtureId' => $this->_fixtureId]);
        $this->assertTrue($response->data['success']);
        $command = MatchCommand::findOne(['fixture_id' => $this->_fixtureId]);
        $this->assertNotNull($command);
        $this->assertSame($this->_teamId, (int) $command->team_id);
        $state = MatchState::findOne(['fixture_id' => $this->_fixtureId]);
        $this->assertSame($action === 'effort' ? 75 : 50, (int) $state->{$side . '_effort_level'});
        $otherSide = $side === 'home' ? 'away' : 'home';
        $this->assertSame(50, (int) $state->{$otherSide . '_effort_level'});
    }

    public static function ownerProvider(): array
    {
        return [['tactic', 'home'], ['tactic', 'away'], ['effort', 'home'], ['effort', 'away']];
    }
}
