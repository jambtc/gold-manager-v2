<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\TrainingController;
use app\models\Player;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * DEP-05: actionProgress()/actionForecast() returned HTTP 200 with
 * {"error":"not found"} for a missing or foreign player. The client
 * (views/training/index.php, web/bundles/training/progression.js,
 * views/player/view.php) only ever reads the JSON body and never checks
 * response.ok, so the status code can be corrected without touching it.
 */
final class TrainingPlayerLookupTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private mixed $_method;
    private array $_query;
    private ?string $_path;
    private int $_teamId;
    private int $_ownPlayerId;
    private int $_foreignPlayerId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_query = Yii::$app->request->queryParams;
        $this->_path = (new \ReflectionProperty(\yii\web\Request::class, '_pathInfo'))->getValue(Yii::$app->request);
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $db  = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'training-lookup-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'Training lookup test ' . bin2hex(random_bytes(6)), 'user_id' => $userId,
            'is_cpu' => 0, 'is_active' => 1, 'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->_teamId = (int) $db->getLastInsertID();

        $own = new Player(['team_id' => $this->_teamId, 'name' => 'Own Player', 'position' => 'MF']);
        $this->assertTrue($own->save(false));
        $this->_ownPlayerId = (int) $own->id;

        $db->createCommand()->insert('{{%team}}', [
            'name' => 'Training lookup foreign ' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0,
            'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $foreignTeamId = (int) $db->getLastInsertID();
        $foreign = new Player(['team_id' => $foreignTeamId, 'name' => 'Foreign Player', 'position' => 'MF']);
        $this->assertTrue($foreign->save(false));
        $this->_foreignPlayerId = (int) $foreign->id;
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->controller = $this->_controller;
        Yii::$app->request->setQueryParams($this->_query);
        Yii::$app->request->setPathInfo($this->_path);
        if ($this->_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->_method;
        }
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    private function call(string $action, array $query): \yii\web\Response
    {
        Yii::$app->request->setQueryParams($query);
        Yii::$app->request->setPathInfo('training/' . $action);
        Yii::$app->controller = new TrainingController('training', Yii::$app);
        return Yii::$app->controller->runAction($action, $query);
    }

    public function testForeignPlayerProgressIs404(): void
    {
        $response = $this->call('progress', ['playerId' => $this->_foreignPlayerId]);
        $this->assertSame(404, $response->statusCode);
        $this->assertSame('not found', $response->data['error']);
    }

    public function testMissingPlayerProgressIs404(): void
    {
        $response = $this->call('progress', ['playerId' => $this->_foreignPlayerId + 999000]);
        $this->assertSame(404, $response->statusCode);
        $this->assertSame('not found', $response->data['error']);
    }

    public function testOwnPlayerProgressStaysOkAndUnaffected(): void
    {
        $response = $this->call('progress', ['playerId' => $this->_ownPlayerId]);
        $this->assertSame(200, $response->statusCode);
        $this->assertArrayNotHasKey('error', $response->data);
        $this->assertSame('Own Player', $response->data['player']['name']);
    }

    public function testForeignPlayerForecastIs404(): void
    {
        $response = $this->call('forecast', ['playerId' => $this->_foreignPlayerId]);
        $this->assertSame(404, $response->statusCode);
        $this->assertSame('not found', $response->data['error']);
    }

    public function testOwnPlayerForecastStaysOkAndUnaffected(): void
    {
        $response = $this->call('forecast', ['playerId' => $this->_ownPlayerId]);
        $this->assertSame(200, $response->statusCode);
        $this->assertArrayNotHasKey('error', $response->data);
        $this->assertArrayHasKey('projections', $response->data);
    }
}
