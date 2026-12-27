<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AchievementService;
use app\components\DailyMissionRewardService;
use app\controllers\SiteController;
use app\models\DailyObjectiveProgress;
use app\models\User;
use Yii;

/**
 * #89: completing a daily mission marks it done; the reward is paid only on an explicit claim.
 */
final class DailyMissionClaimTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995089;
    private const TEAM_ID = 995089;
    private const BUDGET  = 500_000;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_mission_claim_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'mission-claim',
            'telegram_enabled' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'name' => '_mission_claim_team_',
            'budget' => self::BUDGET, 'is_cpu' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout(false);
        Yii::$app->request->setBodyParams([]);
        $this->cleanup();
    }

    public function testCompletingAMissionDoesNotPay(): void
    {
        AchievementService::markDaily(self::USER_ID, 'formation_check');

        $this->assertContains('formation_check', AchievementService::todayProgress(self::USER_ID));
        $this->assertSame(self::BUDGET, $this->budget(), 'Navigation alone must not credit money.');
        $this->assertSame(['formation_check'], AchievementService::claimableToday(self::USER_ID));
    }

    public function testClaimPaysOnceAndOnlyForCompletedMissionsOfToday(): void
    {
        AchievementService::markDaily(self::USER_ID, 'formation_check');

        $this->assertSame(0, DailyMissionRewardService::claim(self::USER_ID, 'market_check'), 'Not completed yet.');
        $this->assertSame(0, DailyMissionRewardService::claim(self::USER_ID, 'not_a_mission'), 'Unknown code.');

        $reward = DailyMissionRewardService::REWARD_PER_MISSION;
        $this->assertSame($reward, DailyMissionRewardService::claim(self::USER_ID, 'formation_check'));
        $this->assertSame(0, DailyMissionRewardService::claim(self::USER_ID, 'formation_check'), 'Second claim pays nothing.');

        $this->assertSame(self::BUDGET + $reward, $this->budget());
        $this->assertSame([], AchievementService::claimableToday(self::USER_ID));
        $this->assertSame($reward, AchievementService::rewardPaidToday(self::USER_ID));
    }

    public function testYesterdaysMissionCannotBeClaimed(): void
    {
        $row = new DailyObjectiveProgress();
        $row->user_id = self::USER_ID;
        $row->date = date('Y-m-d', strtotime('-1 day'));
        $row->objectives = json_encode(['formation_check']);
        $row->rewarded = '[]';
        $row->streak = 0;
        $row->streak_rewarded = '[]';
        $row->save(false);

        $this->assertSame(0, DailyMissionRewardService::claim(self::USER_ID, 'formation_check'));
        $this->assertSame(self::BUDGET, $this->budget());
    }

    public function testClaimActionCreditsAndRedirectsToAFixedPage(): void
    {
        AchievementService::markDaily(self::USER_ID, 'formation_check');
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        Yii::$app->request->setBodyParams(['code' => 'formation_check', 'return' => 'https://evil.example/']);
        $controller = new SiteController('site', Yii::$app, Yii::$app->mailer, new \yii\base\Security());
        Yii::$app->controller = $controller;

        $response = $controller->actionClaimMission();

        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('objectives', $location);
        $this->assertStringNotContainsString('evil.example', $location, 'The return target is never taken from the request.');
        $this->assertTrue(Yii::$app->session->hasFlash('success'));
        $this->assertSame(self::BUDGET + DailyMissionRewardService::REWARD_PER_MISSION, $this->budget());

        Yii::$app->session->removeAllFlashes();
        Yii::$app->request->setBodyParams(['code' => 'formation_check', 'return' => 'dashboard']);
        $response = $controller->actionClaimMission();

        $this->assertStringContainsString('index', (string) $response->headers->get('Location'));
        $this->assertTrue(Yii::$app->session->hasFlash('warning'), 'A second claim is refused.');
        $this->assertSame(self::BUDGET + DailyMissionRewardService::REWARD_PER_MISSION, $this->budget());
    }

    private function budget(): int
    {
        return (int) Yii::$app->db->createCommand('SELECT budget FROM {{%team}} WHERE id = :id', [':id' => self::TEAM_ID])->queryScalar();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%daily_objective_progress}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
