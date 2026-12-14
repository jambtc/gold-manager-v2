<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\StreamController;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

final class StreamAuthorizationTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_fixtureId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        $ids = [];
        foreach (['Home', 'Away'] as $name) {
            $db->createCommand()->insert('{{%team}}', ['name' => 'Stream test ' . $name . bin2hex(random_bytes(4)), 'budget' => 0, 'is_cpu' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
            $ids[] = (int) $db->getLastInsertID();
        }
        $db->createCommand()->insert('{{%competition}}', ['name' => 'Stream test', 'type' => 'friendly', 'season' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
        $competitionId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%fixture}}', ['competition_id' => $competitionId, 'home_team_id' => $ids[0], 'away_team_id' => $ids[1], 'match_date' => $now, 'status' => 2, 'season' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
        $this->_fixtureId = (int) $db->getLastInsertID();
        Yii::$app->response->clear();
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity(null);
        Yii::$app->request->setQueryParams([]);
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    /** @dataProvider identityProvider */
    public function testSpectatorPolicy(?string $role, string $status, int $expected): void
    {
        $identity = $role === null ? null : new User(['id' => 999889, 'username' => 'stream-test', 'role' => $role, 'status' => $status]);
        Yii::$app->user->setIdentity($identity);
        Yii::$app->request->setQueryParams(['fixtureId' => (string) $this->_fixtureId]);
        $response = (new StreamController('stream', Yii::$app))->actionAuthorize();
        $this->assertSame($expected, $response->statusCode);
        $this->assertSame('', $response->data);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public static function identityProvider(): array
    {
        return [
            [null, 'active', 401],
            ['manager', 'active', 204],
            ['admin', 'active', 204],
            ['manager', 'banned', 403],
            ['manager', 'pending', 403],
            ['invalid-role', 'active', 403],
        ];
    }

    /** @dataProvider invalidIdProvider */
    public function testInvalidIdsAreRejected(mixed $value): void
    {
        Yii::$app->user->setIdentity(new User(['id' => 999889, 'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE]));
        Yii::$app->request->setQueryParams(['fixtureId' => $value]);
        $response = (new StreamController('stream', Yii::$app))->actionAuthorize();
        $this->assertSame(400, $response->statusCode);
    }

    public static function invalidIdProvider(): array
    {
        return [[null], ['0'], ['-1'], ['01'], ['1junk'], ['2147483648'], [['1']]];
    }

    public function testMissingFixtureAndAnonymousEnumeration(): void
    {
        Yii::$app->request->setQueryParams(['fixtureId' => '2147483647']);
        Yii::$app->user->setIdentity(new User(['id' => 999889, 'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE]));
        $controller = new StreamController('stream', Yii::$app);
        $this->assertSame(404, $controller->actionAuthorize()->statusCode);
        Yii::$app->user->setIdentity(null);
        $this->assertSame(401, $controller->actionAuthorize()->statusCode);
    }
}
