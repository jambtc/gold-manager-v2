<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\LoginForm;
use app\models\User;
use Yii;
use yii\base\Security;

/**
 * SIP-0207 Phase 1b — a user suspended by moderation (STATUS_BANNED) cannot log in even
 * with the correct password.
 */
final class BannedLoginTest extends \Codeception\Test\Unit
{
    protected function _before(): void
    {
        Yii::$app->db->createCommand()->delete('{{%user}}', ['username' => 'banned_probe'])->execute();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username'      => 'banned_probe',
            'role'          => 'manager',
            'status'        => User::STATUS_BANNED,
            'password_hash' => Yii::$app->security->generatePasswordHash('demo'),
            'auth_key'      => 'banned-probe-key',
            'access_token'  => 'banned-probe-token',
            'created_at'    => $now,
            'updated_at'    => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->db->createCommand()->delete('{{%user}}', ['username' => 'banned_probe'])->execute();
    }

    public function testBannedUserCannotLogInWithCorrectPassword(): void
    {
        $model = new LoginForm(new Security(), ['username' => 'banned_probe', 'password' => 'demo']);

        $this->assertFalse($model->login());
        $this->assertTrue(Yii::$app->user->isGuest);
        $this->assertArrayHasKey('password', $model->errors);
        $this->assertStringContainsStringIgnoringCase('suspended', implode(' ', $model->errors['password']));
    }
}
