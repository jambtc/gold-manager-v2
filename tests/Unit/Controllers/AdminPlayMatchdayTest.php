<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\AdminController;
use app\models\Fixture;
use app\models\Standing;
use app\models\User;
use Yii;

/**
 * SIP-0251: l'azione web admin "Gioca prossima giornata" (POST /admin/play-matchday) avanza il
 * campionato e reindirizza alle competizioni.
 */
final class AdminPlayMatchdayTest extends \Codeception\Test\Unit
{
    private const ADMIN_ID = 995031;
    private const COMP_ID = 995031;
    private const HOME_ID = 995031;
    private const AWAY_ID = 995032;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db  = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::ADMIN_ID, 'username' => '_pm_admin_', 'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'pm-admin',
            'telegram_enabled' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([[self::HOME_ID, '_pm_h_'], [self::AWAY_ID, '_pm_a_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_pm_l_', 'type' => 'league', 'season' => 1,
            'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([self::HOME_ID, self::AWAY_ID] as $tid) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID, 'team_id' => $tid,
                'points' => 0, 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                'goals_for' => 0, 'goals_against' => 0, 'clean_sheets' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID, 'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID, 'match_date' => $now + 86400,
            'status' => Fixture::STATUS_SCHEDULED, 'season' => 1, 'language' => 'it-IT',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setBodyParams([]);
        $this->cleanup();
    }

    public function testAdminPlaysMatchdayInZeroMode(): void
    {
        Yii::$app->user->login(User::findIdentity(self::ADMIN_ID));

        Yii::$app->request->setBodyParams([
            'competition_id' => self::COMP_ID,
            'mode' => 'zero',
            'count' => 1,
        ]);
        $controller = new AdminController('admin', Yii::$app);
        Yii::$app->controller = $controller;

        $response = $controller->actionPlayMatchday();

        $this->assertSame(302, $response->statusCode);
        $this->assertSame(
            Fixture::STATUS_FINISHED,
            (int) Fixture::find()->where(['competition_id' => self::COMP_ID])->select('status')->scalar()
        );
        $home = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID]);
        $this->assertSame(1, (int) $home->played);
        $this->assertSame(1, (int) $home->points);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::ADMIN_ID])->execute();
    }
}
