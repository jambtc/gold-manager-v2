<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\StadiumController;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\web\HttpException;

final class StadiumMutationAccessTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private mixed $_method;
    private bool $_csrf;
    private array $_body;
    private array $_query;
    private ?string $_path;
    private int $_teamId;
    private int $_foreignId;
    private int $_stadiumId;
    private int $_foreignStadiumId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        Yii::$app->controller = new StadiumController('stadium', Yii::$app);
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_csrf = Yii::$app->request->enableCsrfValidation;
        $this->_body = Yii::$app->request->bodyParams;
        $this->_query = Yii::$app->request->queryParams;
        $this->_path = (new \ReflectionProperty(\yii\web\Request::class, '_pathInfo'))->getValue(Yii::$app->request);
        Yii::$app->request->setPathInfo('stadium/upgrade');
        Yii::$app->request->enableCsrfValidation = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'stadium-access-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $teams = [];
        $stadiums = [];
        foreach ([0, 1] as $foreign) {
            $db->createCommand()->insert('{{%team}}', [
                'name' => 'Stadium access ' . bin2hex(random_bytes(6)), 'user_id' => $foreign ? null : $userId,
                'is_cpu' => 1, 'is_active' => 0, 'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $teamId = (int) $db->getLastInsertID();
            $teams[] = $teamId;
            $stadium = new Stadium(['team_id' => $teamId, 'name' => 'Access test stadium', 'level' => 1,
                'capacity' => 10000, 'upgrade_cost' => 100000, 'ticket_price' => 20, 'friendly_ticket_price' => 10, 'failure_active' => 1]);
            $this->assertTrue($stadium->save(false));
            $stadiums[] = (int) $stadium->id;
        }
        [$this->_teamId, $this->_foreignId] = $teams;
        [$this->_stadiumId, $this->_foreignStadiumId] = $stadiums;
        Yii::$app->request->setQueryParams(['id' => $this->_foreignStadiumId, 'team_id' => $this->_foreignId]);
        $this->post();
        Yii::$app->response->clear();
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->controller = $this->_controller;
        Yii::$app->request->enableCsrfValidation = $this->_csrf;
        Yii::$app->request->setBodyParams($this->_body);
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

    private function post(bool $csrf = true, array $override = []): void
    {
        $body = ['name' => 'Ownership stadium', 'ticket_price' => '55', 'friendly_ticket_price' => '12',
            'id' => $this->_foreignStadiumId, 'team_id' => $this->_foreignId];
        if ($csrf) {
            $body[Yii::$app->request->csrfParam] = Yii::$app->request->getCsrfToken();
        }
        Yii::$app->request->setBodyParams(array_replace($body, $override));
    }

    private function snapshot(): array
    {
        return [
            Team::find()->where(['id' => [$this->_teamId, $this->_foreignId]])->orderBy('id')->asArray()->all(),
            Stadium::find()->where(['id' => [$this->_stadiumId, $this->_foreignStadiumId]])->orderBy('id')->asArray()->all(),
            TeamTransaction::find()->where(['team_id' => [$this->_teamId, $this->_foreignId]])->orderBy('id')->asArray()->all(),
        ];
    }

    private function reject(string $action, int $expected): void
    {
        $before = $this->snapshot();
        $status = null;
        try {
            (new StadiumController('stadium', Yii::$app))->runAction($action);
            $status = Yii::$app->response->statusCode;
        } catch (HttpException $exception) {
            $status = $exception->statusCode;
        }
        $this->assertSame($expected, $status);
        $this->assertSame($before, $this->snapshot());
    }

    /** @dataProvider methodProvider */
    public function testMutationsRejectOtherMethods(string $action, string $method): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $this->reject($action, 405);
    }

    public static function methodProvider(): array
    {
        $cases = [];
        foreach (['upgrade', 'update-price', 'rename', 'repair'] as $action) {
            foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $cases[] = [$action, $method];
            }
        }
        return $cases;
    }

    /** @dataProvider actionProvider */
    public function testMissingAndInvalidCsrfAreRejected(string $action): void
    {
        $this->post(false);
        $this->reject($action, 400);
        $this->post(true, [Yii::$app->request->csrfParam => 'invalid-token']);
        $this->reject($action, 400);
    }

    /** @dataProvider actionProvider */
    public function testGuestsCannotMutateStadium(string $action): void
    {
        Yii::$app->user->setIdentity(null);
        $this->reject($action, 302);
    }

    public static function actionProvider(): array
    {
        return [['upgrade'], ['update-price'], ['rename'], ['repair']];
    }

    /** @dataProvider actionProvider */
    public function testValidPostUsesOnlyManagersOwnStadium(string $action): void
    {
        $foreign = Stadium::findOne($this->_foreignStadiumId)->attributes;
        $response = (new StadiumController('stadium', Yii::$app))->runAction($action);
        $this->assertSame(302, $response->statusCode);
        $this->assertSame($foreign, Stadium::findOne($this->_foreignStadiumId)->attributes);
        $this->assertSame(1000000, (int) Team::findOne($this->_foreignId)->budget);
        $this->assertSame(0, (int) TeamTransaction::find()->where(['team_id' => $this->_foreignId])->count());
        $own = Stadium::findOne($this->_stadiumId);
        if ($action === 'upgrade') {
            $this->assertTrue($own->isUnderConstruction());
        } elseif ($action === 'update-price') {
            $this->assertSame(55, (int) $own->ticket_price);
            $this->assertSame(12, (int) $own->friendly_ticket_price);
        } elseif ($action === 'rename') {
            $this->assertSame('Ownership stadium', $own->name);
        } else {
            $this->assertSame(0, (int) $own->failure_active);
        }
    }

    /** @dataProvider invalidInputProvider */
    public function testMalformedInputCannotChangeState(string $action, array $override): void
    {
        $this->post(true, $override);
        $this->reject($action, 400);
    }

    public static function invalidInputProvider(): array
    {
        return [
            ['rename', ['name' => ['invalid']]], ['rename', ['name' => 123]],
            ['update-price', ['ticket_price' => ['55']]], ['update-price', ['friendly_ticket_price' => ['12']]],
            ['update-price', ['ticket_price' => '55x']], ['update-price', ['ticket_price' => '1e20']],
            ['update-price', ['ticket_price' => '999999999999999999999999999999']],
        ];
    }

    /** @dataProvider priceBoundaryProvider */
    public function testValidIntegerPricesKeepExistingClamps(int $competitive, int $friendly, int $expectedCompetitive, int $expectedFriendly): void
    {
        $this->post(true, ['ticket_price' => (string) $competitive, 'friendly_ticket_price' => (string) $friendly]);
        (new StadiumController('stadium', Yii::$app))->runAction('update-price');
        $stadium = Stadium::findOne($this->_stadiumId);
        $this->assertSame($expectedCompetitive, (int) $stadium->ticket_price);
        $this->assertSame($expectedFriendly, (int) $stadium->friendly_ticket_price);
        $this->assertSame(1000000, (int) Team::findOne($this->_teamId)->budget);
    }

    public static function priceBoundaryProvider(): array
    {
        return [[0, 0, 5, 0], [999, 999, 200, 100], [-10, -10, 5, 0], [5, 100, 5, 100]];
    }

    public function testRejectedPriceSaveCannotReportSuccess(): void
    {
        $before = $this->snapshot();
        Yii::$app->session->removeFlash('success');
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on(Stadium::class, Stadium::EVENT_BEFORE_UPDATE, $handler);
        try {
            $this->expectException(\RuntimeException::class);
            (new StadiumController('stadium', Yii::$app))->runAction('update-price');
        } finally {
            Event::off(Stadium::class, Stadium::EVENT_BEFORE_UPDATE, $handler);
            $this->assertSame($before, $this->snapshot());
            $this->assertFalse(Yii::$app->session->hasFlash('success'));
        }
    }
}
