<?php

declare(strict_types=1);

namespace app\components;

use app\models\DailyObjectiveProgress;
use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\WeeklyMissionProgress;
use Yii;

/**
 * SIP-0213 B-D: idempotent weekly mission, perfect-week and streak payouts.
 */
final class MissionRewardService
{
    public const WEEKLY_TIER_REWARDS = [
        'easy' => 5000,
        'medium' => 10000,
        'hard' => 15000,
    ];

    public const PERFECT_WEEK_REWARD = 10000;
    public const WEEKLY_CAP = 40000;

    public const STREAK_REWARDS = [
        3 => 3000,
        7 => 10000,
        14 => 25000,
        30 => 60000,
    ];

    public static function weeklyAmount(string $tier): int
    {
        return self::WEEKLY_TIER_REWARDS[$tier] ?? 0;
    }

    public static function creditWeeklyMission(
        WeeklyMissionProgress $row,
        string $code,
        string $tier,
        string $title
    ): int {
        try {
            $tx = Yii::$app->db->beginTransaction();
            try {
                self::lockRow($row);
                if ($row->isRewarded($code)) {
                    $tx->commit();
                    return 0;
                }

                $team = self::humanTeam((int) $row->user_id);
                $amount = min(self::weeklyAmount($tier), self::weeklyCapRemaining($row));
                if ($team === null || $amount <= 0) {
                    $tx->commit();
                    return 0;
                }
                self::lockRow($team);

                $rewarded = $row->getRewardedCodes();
                $rewarded[] = $code;
                $team->budget += $amount;
                $team->save(false, ['budget']);
                TeamTransaction::log(
                    (int) $team->id,
                    TeamTransaction::CAT_WEEKLY_MISSION,
                    $amount,
                    Yii::t('app', 'Weekly mission: {mission}', ['mission' => $title])
                );
                $row->rewarded = json_encode(array_values(array_unique($rewarded)), JSON_THROW_ON_ERROR);
                $row->save(false, ['rewarded']);
                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                throw $e;
            }

            UserLanguage::run((int) $row->user_id, static fn () => NewsService::create(
                (int) $row->user_id,
                NewsItem::CAT_SYSTEM,
                '🎯',
                Yii::t('app', 'Weekly mission completed: {title}', ['title' => $title]),
                Yii::t('app', 'Mission reward credited: €{amount}.', [
                    'amount' => number_format($amount, 0, ',', '.'),
                ]),
                '/site/objectives',
                1
            ));

            return $amount;
        } catch (\Throwable $e) {
            Yii::warning('Weekly mission payout failed: ' . $e->getMessage(), __METHOD__);
            return 0;
        }
    }

    public static function creditPerfectWeek(WeeklyMissionProgress $row): int
    {
        try {
            $tx = Yii::$app->db->beginTransaction();
            try {
                self::lockRow($row);
                $missions = $row->getMissions();
                $allCompleted = $missions !== [] && count(array_filter(
                    $missions,
                    static fn(array $mission): bool => !empty($mission['completed'])
                )) === count($missions);
                if ((int) $row->bonus_rewarded === 1 || !$allCompleted) {
                    $tx->commit();
                    return 0;
                }

                $team = self::humanTeam((int) $row->user_id);
                $amount = min(self::PERFECT_WEEK_REWARD, self::weeklyCapRemaining($row));
                if ($team === null || $amount <= 0) {
                    $tx->commit();
                    return 0;
                }
                self::lockRow($team);

                $team->budget += $amount;
                $team->save(false, ['budget']);
                TeamTransaction::log(
                    (int) $team->id,
                    TeamTransaction::CAT_WEEKLY_MISSION,
                    $amount,
                    Yii::t('app', 'Perfect week bonus')
                );
                $row->bonus_rewarded = 1;
                $row->save(false, ['bonus_rewarded']);
                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                throw $e;
            }

            UserLanguage::run((int) $row->user_id, static fn () => NewsService::create(
                (int) $row->user_id,
                NewsItem::CAT_SYSTEM,
                '🏆',
                Yii::t('app', 'Perfect week completed'),
                Yii::t('app', 'All weekly missions completed: bonus €{amount}.', [
                    'amount' => number_format($amount, 0, ',', '.'),
                ]),
                '/site/objectives',
                1
            ));

            return $amount;
        } catch (\Throwable $e) {
            Yii::warning('Perfect week payout failed: ' . $e->getMessage(), __METHOD__);
            return 0;
        }
    }

    public static function creditStreak(DailyObjectiveProgress $row): int
    {
        try {
            $tx = Yii::$app->db->beginTransaction();
            try {
                self::lockRow($row);
                $threshold = (int) $row->streak;
                $amount = self::STREAK_REWARDS[$threshold] ?? 0;
                if ($amount <= 0 || $row->isStreakRewarded($threshold)) {
                    $tx->commit();
                    return 0;
                }

                $team = self::humanTeam((int) $row->user_id);
                if ($team === null) {
                    $tx->commit();
                    return 0;
                }
                self::lockRow($team);

                $rewarded = $row->getRewardedStreakThresholds();
                $rewarded[] = $threshold;
                $team->budget += $amount;
                $team->save(false, ['budget']);
                TeamTransaction::log(
                    (int) $team->id,
                    TeamTransaction::CAT_STREAK_REWARD,
                    $amount,
                    Yii::t('app', '{days}-day mission streak', ['days' => $threshold])
                );
                $row->streak_rewarded = json_encode(array_values(array_unique($rewarded)), JSON_THROW_ON_ERROR);
                $row->save(false, ['streak_rewarded']);
                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                throw $e;
            }

            UserLanguage::run((int) $row->user_id, static fn () => NewsService::create(
                (int) $row->user_id,
                NewsItem::CAT_SYSTEM,
                '🔥',
                Yii::t('app', '{days}-day streak!', ['days' => $threshold]),
                Yii::t('app', 'Streak reward credited: €{amount}.', [
                    'amount' => number_format($amount, 0, ',', '.'),
                ]),
                '/site/objectives',
                1
            ));

            return $amount;
        } catch (\Throwable $e) {
            Yii::warning('Mission streak payout failed: ' . $e->getMessage(), __METHOD__);
            return 0;
        }
    }

    public static function weeklyPaid(WeeklyMissionProgress $row): int
    {
        $catalogue = WeeklyMissionService::catalogue();
        $paid = 0;
        foreach ($row->getRewardedCodes() as $code) {
            $paid += self::weeklyAmount((string) ($catalogue[$code]['tier'] ?? ''));
        }
        if ((int) $row->bonus_rewarded === 1) {
            $paid += self::PERFECT_WEEK_REWARD;
        }

        return min(self::WEEKLY_CAP, $paid);
    }

    private static function weeklyCapRemaining(WeeklyMissionProgress $row): int
    {
        return max(0, self::WEEKLY_CAP - self::weeklyPaid($row));
    }

    private static function humanTeam(int $userId): ?Team
    {
        $team = Team::findOne(['user_id' => $userId]);

        return $team !== null && (int) $team->is_cpu === 0 ? $team : null;
    }

    /** Reload an ActiveRecord under a row lock inside the current transaction. */
    private static function lockRow(\yii\db\ActiveRecord $row): void
    {
        $id = (int) $row->getPrimaryKey();
        if ($id <= 0) {
            throw new \RuntimeException('Cannot lock an unsaved reward record.');
        }

        Yii::$app->db->createCommand(
            'SELECT id FROM ' . Yii::$app->db->quoteTableName($row::tableName()) . ' WHERE id = :id FOR UPDATE',
            [':id' => $id]
        )->queryScalar();
        $row->refresh();
    }
}
