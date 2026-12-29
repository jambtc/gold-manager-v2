<?php

declare(strict_types=1);

namespace app\components;

use app\models\Contract;
use app\models\Player;
use Yii;

/**
 * Issue #87: the reason next to a value that would otherwise read as a bug (condition 0%,
 * morale in crisis, a player that cannot be lined up). Each reason comes from the same rule
 * the daily job applies, never from a guess.
 */
final class PlayerStatusReason
{
    /** Below this the daily job counts a week of morale crisis. */
    public const MORALE_CRISIS = 25;

    /** Why the player cannot be lined up, or null when available. */
    public static function unavailable(Player $player): ?string
    {
        $weeks = (int) ($player->injury_weeks ?? 0);
        if ($weeks > 0) {
            return Yii::t('app', 'Injured for {weeks} week(s): cannot be lined up.', ['weeks' => $weeks]);
        }
        $matches = (int) ($player->suspended_matches ?? 0);
        if ($matches > 0) {
            return Yii::t('app', 'Suspended for {matches} match(es): cannot be lined up.', ['matches' => $matches]);
        }

        return null;
    }

    /**
     * Why condition is below the bench floor, or null when there is nothing to explain.
     * Injured players are explained by the injury itself.
     */
    public static function condition(Player $player, int $recentMinutes): ?string
    {
        if ((int) ($player->injury_weeks ?? 0) > 0
            || (int) $player->condition >= ConditionRhythmHelper::FLOOR
            || $recentMinutes >= ConditionRhythmHelper::MIN_MINUTES
        ) {
            return null;
        }

        return Yii::t('app', 'No match in the last {days} days: condition climbs back to {floor}% by itself, faster by playing.', [
            'days' => ConditionRhythmHelper::RHYTHM_WINDOW_DAYS,
            'floor' => ConditionRhythmHelper::FLOOR,
        ]);
    }

    /** Why morale is in crisis, or null when it is not. */
    public static function morale(Player $player, ?Contract $contract, int $leagueSeason, int $recentMinutes): ?string
    {
        if ((int) $player->morale >= self::MORALE_CRISIS) {
            return null;
        }

        $causes = [];
        if ((int) ($player->injury_weeks ?? 0) > 0) {
            $causes[] = Yii::t('app', 'injured');
        }
        if (ExpiringContractMorale::penaltyFor($contract, $leagueSeason) > 0) {
            $causes[] = Yii::t('app', 'contract ending this season');
        }
        if ($recentMinutes < ConditionRhythmHelper::MIN_MINUTES) {
            $causes[] = Yii::t('app', 'not playing');
        }
        if ($causes === []) {
            return Yii::t('app', 'Low morale: wins and playing time raise it.');
        }

        return Yii::t('app', 'Low morale: {causes}.', ['causes' => implode(', ', $causes)]);
    }
}
