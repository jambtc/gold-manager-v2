<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\SeasonHelper;
use app\controllers\StaffController;
use app\models\Staff;
use app\models\User;
use Yii;

/**
 * SIP-0252: rinnovo contratto staff. Estende contract_ends (così il rollover non lo elimina),
 * applica lo stipendio multi-stagione e un bonus di motivazione; rifiuta se il budget non basta.
 */
final class StaffRenewalTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995051;
    private const TEAM_ID = 995051;
    private const COMP_ID = 995051;
    private const STAFF_ID = 9950511;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_staff_renew_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'staff-renew',
            'telegram_enabled' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'name' => '_staff_renew_team_',
            'budget' => 1_000_000, 'is_cpu' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        // Una lega stagione 2 -> currentLeagueSeason() = 2.
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_staff_renew_league_', 'type' => 'league',
            'season' => 2, 'country_code' => 'IT', 'tier' => 1, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%staff}}', [
            'id' => self::STAFF_ID, 'team_id' => self::TEAM_ID, 'name' => 'Mister Test',
            'role' => Staff::ROLE_HEAD_COACH, 'ability' => 80, 'experience' => 40, 'age' => 50,
            'motivation' => 60, 'contract_start' => 1, 'contract_ends' => 2, 'salary' => 50_000,
            'termination_fee' => 0, 'efficiency' => 70, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setBodyParams([]);
        $this->cleanup();
    }

    public function testRenewExtendsContractAndBumpsMotivation(): void
    {
        $season = SeasonHelper::currentLeagueSeason();
        $this->assertSame(2, $season);

        $this->login();
        Yii::$app->request->setBodyParams(['seasons' => 2]);
        $controller = new StaffController('staff', Yii::$app);
        Yii::$app->controller = $controller;

        $response = $controller->actionRenew(self::STAFF_ID);
        $this->assertSame(302, $response->statusCode);

        $staff = Staff::findOne(self::STAFF_ID);
        $this->assertSame($season + 2, (int) $staff->contract_ends, 'Contratto esteso di 2 stagioni.');
        $this->assertGreaterThan($season, (int) $staff->contract_ends, 'Sopravvive al prossimo rollover.');
        $this->assertSame(45_000, (int) $staff->salary, 'Sconto 2 stagioni (0.90).');
        $this->assertSame(70, (int) $staff->motivation, 'Motivazione +10.');
        // Nessun addebito immediato: lo stipendio si paga a rate settimanali.
        $this->assertSame(1_000_000, (int) \app\models\Team::findOne(self::TEAM_ID)->budget);
    }

    public function testRenewRefusedWhenBudgetInsufficient(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', ['budget' => 100], ['id' => self::TEAM_ID])->execute();

        $this->login();
        Yii::$app->request->setBodyParams(['seasons' => 1]);
        $controller = new StaffController('staff', Yii::$app);
        Yii::$app->controller = $controller;

        $controller->actionRenew(self::STAFF_ID);

        $staff = Staff::findOne(self::STAFF_ID);
        $this->assertSame(2, (int) $staff->contract_ends, 'Contratto invariato: rinnovo rifiutato.');
    }

    private function login(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%staff}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
