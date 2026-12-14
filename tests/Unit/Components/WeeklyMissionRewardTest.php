<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MissionRewardService;
use app\components\WeeklyMissionService;
use app\models\DailyObjectiveProgress;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\WeeklyMissionProgress;
use Yii;

/** SIP-0213 B-D: weekly, perfect-week and streak payout regression tests. */
final class WeeklyMissionRewardTest extends \Codeception\Test\Unit
{
    private const USER_ID = 99881;
    private const TEAM_ID = 99881;
    private const STARTING_BUDGET = 100000;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();

        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_test_weekly_reward_',
            'password_hash' => 'x',
            'auth_key' => 'k',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'user_id' => self::USER_ID,
            'is_cpu' => 0,
            'name' => '_test_weekly_reward_',
            'budget' => self::STARTING_BUDGET,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%weekly_mission_progress}}', [
            'user_id' => self::USER_ID,
            'week_start' => WeeklyMissionService::currentWeekStart(),
            'missions' => json_encode([
                ['code' => 'week_play_1', 'target' => 1, 'current' => 1, 'completed' => true],
                ['code' => 'week_transfer_1', 'target' => 1, 'current' => 1, 'completed' => true],
                ['code' => 'week_upgrade_1', 'target' => 1, 'current' => 1, 'completed' => true],
            ], JSON_THROW_ON_ERROR),
            'rewarded' => '[]',
            'bonus_rewarded' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testWeeklyMissionPaysOnceAndLogsTransaction(): void
    {
        $row = $this->weeklyRow();

        verify(MissionRewardService::creditWeeklyMission($row, 'week_play_1', 'easy', 'Match Day'))
            ->equals(5000);
        verify(MissionRewardService::creditWeeklyMission($row, 'week_play_1', 'easy', 'Match Day'))
            ->equals(0);

        verify((int) Team::findOne(self::TEAM_ID)->budget)->equals(self::STARTING_BUDGET + 5000);
        verify(TeamTransaction::find()->where([
            'team_id' => self::TEAM_ID,
            'category' => TeamTransaction::CAT_WEEKLY_MISSION,
        ])->count())->equals('1');
    }

    public function testPerfectWeekReachesButNeverExceedsWeeklyCap(): void
    {
        $row = $this->weeklyRow();
        verify(MissionRewardService::creditWeeklyMission($row, 'week_play_1', 'easy', 'Match Day'))->equals(5000);
        verify(MissionRewardService::creditWeeklyMission($row, 'week_transfer_1', 'medium', 'Deal Maker'))->equals(10000);
        verify(MissionRewardService::creditWeeklyMission($row, 'week_upgrade_1', 'hard', 'Club Builder'))->equals(15000);
        verify(MissionRewardService::creditPerfectWeek($row))->equals(10000);
        verify(MissionRewardService::creditPerfectWeek($row))->equals(0);

        $row->refresh();
        verify(MissionRewardService::weeklyPaid($row))->equals(MissionRewardService::WEEKLY_CAP);
        verify((int) Team::findOne(self::TEAM_ID)->budget)
            ->equals(self::STARTING_BUDGET + MissionRewardService::WEEKLY_CAP);
    }

    public function testPerfectWeekRequiresEveryAssignedMissionCompleted(): void
    {
        $row = $this->weeklyRow();
        $missions = $row->getMissions();
        $missions[2]['completed'] = false;
        $row->setMissions($missions);
        $row->save(false, ['missions']);

        verify(MissionRewardService::creditPerfectWeek($row))->equals(0);
        verify((int) Team::findOne(self::TEAM_ID)->budget)->equals(self::STARTING_BUDGET);
    }

    public function testThreeDayStreakPaysOnceAndUsesDedicatedCategory(): void
    {
        $row = new DailyObjectiveProgress();
        $row->user_id = self::USER_ID;
        $row->date = date('Y-m-d');
        $row->objectives = '[]';
        $row->rewarded = '[]';
        $row->streak = 3;
        $row->streak_rewarded = '[]';
        $row->save(false);

        verify(MissionRewardService::creditStreak($row))->equals(3000);
        verify(MissionRewardService::creditStreak($row))->equals(0);
        verify((int) Team::findOne(self::TEAM_ID)->budget)->equals(self::STARTING_BUDGET + 3000);
        verify(TeamTransaction::find()->where([
            'team_id' => self::TEAM_ID,
            'category' => TeamTransaction::CAT_STREAK_REWARD,
        ])->count())->equals('1');
    }

    public function testConfiguredTierRewardsAndPerfectBonusMatchCap(): void
    {
        verify(array_sum(MissionRewardService::WEEKLY_TIER_REWARDS) + MissionRewardService::PERFECT_WEEK_REWARD)
            ->equals(MissionRewardService::WEEKLY_CAP);
        verify(array_keys(MissionRewardService::STREAK_REWARDS))->equals([3, 7, 14, 30]);
    }

    private function weeklyRow(): WeeklyMissionProgress
    {
        return WeeklyMissionProgress::findOne([
            'user_id' => self::USER_ID,
            'week_start' => WeeklyMissionService::currentWeekStart(),
        ]);
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%news_item}}', ['user_id' => self::USER_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%daily_objective_progress}}', ['user_id' => self::USER_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%weekly_mission_progress}}', ['user_id' => self::USER_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
