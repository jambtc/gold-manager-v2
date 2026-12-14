<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\StandingController;
use app\models\User;
use Yii;

final class StandingSeasonScopeTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995261;
    private const COMP_ID = 995261;
    private const TEAM_IDS = [995261, 995262];

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_standing_season_',
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'password_hash' => 'x',
            'auth_key' => 'standing-season',
            'telegram_enabled' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        foreach (self::TEAM_IDS as $index => $teamId) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId,
                'user_id' => $index === 0 ? self::USER_ID : null,
                'name' => '_standing_team_' . $teamId,
                'is_cpu' => $index === 0 ? 0 : 1,
                'budget' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID,
            'name' => '_standing_comp_',
            'type' => 'league',
            'season' => 2,
            'country_code' => 'IT',
            'tier' => 2,
            'group_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        foreach (self::TEAM_IDS as $position => $teamId) {
            $common = [
                'competition_id' => self::COMP_ID,
                'team_id' => $teamId,
                'played' => 0,
                'won' => 0,
                'drawn' => 0,
                'lost' => 0,
                'goals_for' => 0,
                'goals_against' => 0,
            ];
            $db->createCommand()->insert('{{%standing}}', $common + [
                'points' => 0,
                'clean_sheets' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $db->createCommand()->insert('{{%standing_archive}}', $common + [
                'standing_id' => $position + 1,
                'season' => 1,
                'final_position' => $position + 1,
                'points' => $position === 0 ? 42 : 21,
                'archived_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        $this->cleanup();
    }

    public function testHistoricalStandingUsesArchivedSnapshot(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new StandingController('standing', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex(self::COMP_ID, 1);

        $this->assertStringContainsString('Season 1', $html);
        $this->assertStringContainsString('>42<', str_replace(["\n", "\r", ' '], '', $html));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%standing_archive}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_IDS])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
