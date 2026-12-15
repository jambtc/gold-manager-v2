<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\PlayerValuator;
use app\controllers\ContractController;
use app\models\Contract;
use app\models\Player;
use app\models\User;
use Yii;

final class ContractYouthTerminationTest extends \Codeception\Test\Unit
{
    private const USER_ID = 99841;
    private const TEAM_ID = 99841;
    private const PLAYER_ID = 998411;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        Yii::$app->set('playerValuator', ['class' => PlayerValuator::class]);

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_test_contract_youth_terminate_',
            'password_hash' => 'x',
            'auth_key' => 'test-contract-youth-auth',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'user_id' => self::USER_ID,
            'name' => '_test_contract_youth_terminate_',
            'budget' => 1_000_000,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID,
            'team_id' => self::TEAM_ID,
            'is_youth' => 1,
            'name' => 'Test Youth Contract',
            'number' => null,
            'position' => 'FW',
            'age' => 18,
            'general_skill' => 50,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID,
            'team_id' => self::TEAM_ID,
            'salary' => 10_000,
            'termination_fee' => 0,
            'season_start' => 1,
            'season_end' => 2,
            'status' => Contract::STATUS_ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%player_pool}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }

    public function testAcademyPlayerContractCanBeTerminatedWithout404(): void
    {
        $user = User::findIdentity(self::USER_ID);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);

        $controller = new ContractController('contract', Yii::$app);
        Yii::$app->controller = $controller;
        $response = $controller->actionTerminate(self::PLAYER_ID);

        $this->assertSame(302, $response->statusCode);
        $this->assertNull(Player::findOne(self::PLAYER_ID)?->team_id);
        $this->assertSame(
            Contract::STATUS_TERMINATED,
            Contract::findOne(['player_id' => self::PLAYER_ID])?->status
        );
    }
}
