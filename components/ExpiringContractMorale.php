<?php

declare(strict_types=1);

namespace app\components;

use app\models\Contract;
use Yii;

/**
 * #104 — morale cost of a contract that ends in the current league season.
 *
 * Applied at most once per ISO week per team, by the first daily training pass of the week.
 * It does not depend on the last match, so a friendly does not soften it. Renewing the
 * contract (season_end after the current season) stops it.
 */
final class ExpiringContractMorale
{
    public const WEEKLY_PENALTY = 2;
    public const LOG_STAT       = 'morale_contract_week';

    /** ISO year + week (e.g. 202652): unique across years. */
    public static function weekKey(int $timestamp): int
    {
        return (int) date('oW', $timestamp);
    }

    public static function penaltyFor(?Contract $contract, int $leagueSeason): int
    {
        if ($contract === null || $contract->status !== Contract::STATUS_ACTIVE) {
            return 0;
        }

        return (int) $contract->season_end <= $leagueSeason ? self::WEEKLY_PENALTY : 0;
    }

    public static function alreadyApplied(int $teamId, int $weekKey): bool
    {
        return (bool) Yii::$app->db->createCommand(
            'SELECT 1 FROM {{%training_log}} WHERE team_id = :t AND stat = :s AND new_value = :w LIMIT 1',
            [':t' => $teamId, ':s' => self::LOG_STAT, ':w' => $weekKey]
        )->queryScalar();
    }

    public static function markApplied(int $teamId, int $weekKey, int $week, int $now): void
    {
        Yii::$app->db->createCommand()->insert('{{%training_log}}', [
            'team_id'    => $teamId,
            'player_id'  => 0,
            'week'       => $week,
            'season'     => SeasonHelper::TRAINING_STORAGE_SEASON,
            'stat'       => self::LOG_STAT,
            'xp_gained'  => 0,
            'new_value'  => $weekKey,
            'created_at' => $now,
        ])->execute();
    }
}
