<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AccountAccessFilter;
use app\components\BankruptcyCheckFilter;
use app\models\LoginForm;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\base\Action;
use yii\db\Transaction;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;

final class AccountAccessTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private int $_userId;
    private string $_username;
    private string $_token;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_username = 'account-access-' . bin2hex(random_bytes(6));
        $this->_token = bin2hex(random_bytes(24));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => $this->_username, 'password_hash' => Yii::$app->security->generatePasswordHash('test-only'),
            'auth_key' => 'test-only', 'access_token' => $this->_token,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_userId = (int) Yii::$app->db->getLastInsertID();
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    /** @dataProvider restoredStatusProvider */
    public function testIdentityReloadAndTokenFollowCurrentStatus(string $status, bool $allowed): void
    {
        $initial = User::findIdentity($this->_userId);
        $this->assertNotNull($initial);
        User::updateAll(['status' => $status], ['id' => $this->_userId]);
        $this->assertSame($allowed, User::findIdentity($this->_userId) !== null);
        $this->assertSame($allowed, User::findIdentityByAccessToken($this->_token) !== null);
    }

    public static function restoredStatusProvider(): array
    {
        return [['active', true], ['pending', true], ['error', true], ['banned', false], ['deleted', false]];
    }

    /** @dataProvider deniedLoginProvider */
    public function testCorrectPasswordCannotRestoreRevokedAccount(string $status): void
    {
        User::updateAll(['status' => $status], ['id' => $this->_userId]);
        $form = new LoginForm(Yii::$app->security, ['username' => $this->_username, 'password' => 'test-only']);
        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('password', $form->errors);
    }

    public static function deniedLoginProvider(): array
    {
        return [['banned'], ['deleted']];
    }

    public function testUnknownPolicyValuesAndEmptyTokensFailClosed(): void
    {
        $this->assertFalse((new User(['role' => 'unknown', 'status' => 'active']))->canAuthenticate());
        $this->assertFalse((new User(['role' => 'admin', 'status' => 'unknown']))->canAuthenticate());
        $this->assertFalse((new User(['role' => 'admin', 'status' => 'banned']))->canAuthenticate());
        $this->assertFalse((new User(['role' => 'admin', 'status' => 'pending']))->isReady());
        $this->assertFalse((new User(['role' => 'admin', 'status' => 'banned']))->isReady());
        $this->assertFalse((new User(['role' => 'unknown', 'status' => 'active']))->isReady());
        $this->assertTrue((new User(['role' => 'admin', 'status' => 'active']))->isReady());
        foreach ([null, '', [], 123] as $token) {
            $this->assertNull(User::findIdentityByAccessToken($token));
        }
    }

    private function action(string $route): Action
    {
        $parts = explode('/', $route);
        $id = array_pop($parts);
        return new Action($id, new Controller(implode('/', $parts), Yii::$app));
    }

    /** @dataProvider privateAccessProvider */
    public function testPrivateRoutesRequireActiveAccount(string $role, string $status, string $route, bool $allowed): void
    {
        Yii::$app->user->setIdentity(new User(['id' => $this->_userId, 'role' => $role, 'status' => $status]));
        if (!$allowed) {
            $this->expectException(ForbiddenHttpException::class);
        }
        $this->assertTrue((new AccountAccessFilter())->beforeAction($this->action($route)));
    }

    public static function privateAccessProvider(): array
    {
        $cases = [];
        foreach (['contract/renew', 'training/progress', 'scouting/report', 'notification/poll', 'notification/stream', 'admin/index', 'api/private', 'api/v1/user/status-extra'] as $route) {
            foreach ([['manager', 'active', true], ['admin', 'active', true], ['manager', 'pending', false], ['manager', 'error', false], ['admin', 'banned', false], ['unknown', 'active', false]] as [$role, $status, $allowed]) {
                $cases[] = [$role, $status, $route, $allowed];
            }
        }
        return $cases;
    }

    /** @dataProvider recoveryRouteProvider */
    public function testSetupRecoveryAndPublicRoutesRemainAccessible(string $route): void
    {
        Yii::$app->user->setIdentity(User::findOne($this->_userId));
        User::updateAll(['status' => User::STATUS_PENDING], ['id' => $this->_userId]);
        Yii::$app->user->setIdentity(User::findOne($this->_userId));
        $action = $this->action($route);
        $this->assertTrue((new AccountAccessFilter())->beforeAction($action));
        $this->assertTrue((new BankruptcyCheckFilter())->beforeAction($action));
    }

    public static function recoveryRouteProvider(): array
    {
        return array_map(static fn($route) => [$route], [
            'site/pending', 'api/v1/user/status', 'api/user-status', 'site/logout',
            'site/login', 'site/privacy', 'site/error', 'user/profile',
            'user/request-deletion', 'user/cancel-deletion', 'share/result',
            'user/public-profile', 'team/profile',
        ]);
    }

    public function testPendingHomeRedirectAndGuestPolicy(): void
    {
        Yii::$app->user->setIdentity(new User(['id' => $this->_userId, 'role' => 'manager', 'status' => 'pending']));
        $filter = new AccountAccessFilter();
        $this->assertFalse($filter->beforeAction($this->action('site/index')));
        $this->assertStringContainsString('site/pending', urldecode(Yii::$app->response->headers->get('Location')));
        Yii::$app->user->setIdentity(null);
        $this->assertTrue($filter->beforeAction($this->action('site/index')));
        $this->assertTrue($filter->beforeAction($this->action('contract/renew')), 'Controller retains responsibility for guest denial');
    }
}
