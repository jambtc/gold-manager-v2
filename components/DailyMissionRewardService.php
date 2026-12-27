<?php

declare(strict_types=1);

namespace app\components;

use app\models\DailyObjectiveProgress;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0213 Part A: pays the daily missions tracked by SIP-0100.
 *
 * #89: completing a mission no longer pays it. The manager claims each completed mission
 * explicitly, on the same day, through claim().
 *
 * All methods are static and silent — a payout failure must never block the
 * objective itself from being marked as completed.
 */
final class DailyMissionRewardService
{
    /**
     * Flat reward per mission. Deliberately flat rather than a share of the wage bill:
     * human clubs span ~68k-1.18M weekly wages, so a percentage would pay the richest
     * ~17x the poorest and inflate the top. Flat is meaningful for a small club and
     * ignorable for a big one, which is where inflation would actually hurt.
     */
    public const REWARD_PER_MISSION = 1000;

    /**
     * Part D safety net. The reward list already caps a day at one payout per mission,
     * but this bounds the damage if the pool ever grows or a code is paid twice.
     */
    public const DAILY_CAP = 5000;

    /**
     * #89: claim today's reward for a completed mission. Returns the amount credited;
     * 0 when the code is not one of today's missions, is not completed, was already
     * claimed, or the daily cap is reached.
     */
    public static function claim(int $userId, string $code): int
    {
        $today = date('Y-m-d');
        if (!array_key_exists($code, AchievementService::dailyObjectives($userId, $today))) {
            return 0;
        }

        $row = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => $today]);
        if ($row === null || !$row->isDone($code)) {
            return 0;
        }

        return self::credit($row, $code);
    }

    /**
     * Completed missions of this row that can still be claimed (not paid, cap not reached).
     *
     * @return string[]
     */
    public static function claimableCodes(?DailyObjectiveProgress $row): array
    {
        if ($row === null || self::payableAmount($row) <= 0) {
            return [];
        }

        return array_values(array_diff($row->getCompleted(), $row->getRewardedCodes()));
    }

    /**
     * Pay one mission, once. Returns the amount actually credited (0 = nothing paid).
     */
    public static function credit(DailyObjectiveProgress $row, string $code): int
    {
        try {
            if ($row->isRewarded($code)) {
                return 0;
            }

            // CPU clubs never earn missions (Part D); a user without a club has no wallet.
            $team = Team::findOne(['user_id' => (int) $row->user_id]);
            if (!$team || (int) $team->is_cpu === 1) {
                return 0;
            }

            $tx = Yii::$app->db->beginTransaction();
            try {
                // #89: claims come from a button, so two quick clicks must not pay twice.
                self::lockRow($row);
                $amount = self::payableAmount($row);
                if ($row->isRewarded($code) || $amount <= 0) {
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
                    TeamTransaction::CAT_DAILY_MISSION,
                    $amount,
                    Yii::t('app', 'Daily mission: {mission}', ['mission' => self::label($code)])
                );

                $row->rewarded = json_encode(array_values($rewarded), JSON_THROW_ON_ERROR);
                $row->save(false, ['rewarded']);

                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                throw $e;
            }

            return $amount;
        } catch (\Throwable $e) {
            Yii::warning('Daily mission payout failed: ' . $e->getMessage(), __METHOD__);
            return 0;
        }
    }

    /**
     * What a single mission can still pay today, once the cap is taken into account.
     */
    public static function payableAmount(DailyObjectiveProgress $row): int
    {
        $paidToday = count($row->getRewardedCodes()) * self::REWARD_PER_MISSION;
        $left = self::DAILY_CAP - $paidToday;

        return max(0, min(self::REWARD_PER_MISSION, $left));
    }

    /**
     * Total credited to this manager today.
     */
    public static function paidToday(DailyObjectiveProgress $row): int
    {
        return min(self::DAILY_CAP, count($row->getRewardedCodes()) * self::REWARD_PER_MISSION);
    }

    private static function label(string $code): string
    {
        return AchievementService::dailyObjectiveLabels()[$code] ?? $code;
    }

    /** Reload an ActiveRecord under a row lock inside the current transaction. */
    private static function lockRow(\yii\db\ActiveRecord $row): void
    {
        Yii::$app->db->createCommand(
            'SELECT id FROM ' . Yii::$app->db->quoteTableName($row::tableName()) . ' WHERE id = :id FOR UPDATE',
            [':id' => (int) $row->getPrimaryKey()]
        )->queryScalar();
        $row->refresh();
    }
}
