<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0232 — Condition as match rhythm.
 *
 * Condition is no longer driven mainly by training: it models MATCH SHARPNESS. A player who
 * has played recently gains condition quickly (scaled by minutes: a starter more than a
 * substitute); a player left out decays slowly (asymmetric: decay << gain) toward a floor.
 * Training still contributes a reduced RESIDUAL so a benched-but-trained player does not crash,
 * but the full ceiling is reached only by playing. Form stays training-driven (unchanged).
 *
 * All match types count the same (league + friendly + youth) because "played recently" is read
 * from player_stat.minutes_played, which every engine writes.
 *
 * Parameters are named and env-overridable so the balance can be calibrated without a redeploy.
 */
final class ConditionRhythmHelper
{
    /** Full match-sharp ceiling, reachable only by playing. */
    public const CEILING = 99;

    /** Condition never decays below this from above it (injuries reset separately). */
    public const FLOOR = 40;

    /** Rolling window (days) that counts as "match sharp". */
    public const RHYTHM_WINDOW_DAYS = 7;

    /** Minimum minutes in the window to count as having played. */
    public const MIN_MINUTES = 20;

    private const DEFAULT_MATCH_GAIN_PER_DAY  = 4.0;   // fast
    private const DEFAULT_BENCH_DECAY_PER_DAY = 1.2;   // slow (asymmetric)
    private const DEFAULT_TRAINING_RESIDUAL   = 0.35;  // reduced weight of the old training delta

    public static function matchGainPerDay(): float
    {
        return self::floatEnv('GM_CONDITION_MATCH_GAIN', self::DEFAULT_MATCH_GAIN_PER_DAY);
    }

    public static function benchDecayPerDay(): float
    {
        return self::floatEnv('GM_CONDITION_BENCH_DECAY', self::DEFAULT_BENCH_DECAY_PER_DAY);
    }

    public static function trainingResidualWeight(): float
    {
        return self::floatEnv('GM_CONDITION_TRAINING_RESIDUAL', self::DEFAULT_TRAINING_RESIDUAL);
    }

    /**
     * Daily condition rhythm delta for a player, from minutes played in the window.
     * Positive (gain, scaled by minutes up to a full match) if they played enough; negative
     * (bench decay) otherwise. Gain is strictly larger than decay by design (asymmetry).
     */
    public static function rhythmDelta(int $recentMinutes): float
    {
        if ($recentMinutes < self::MIN_MINUTES) {
            return -self::benchDecayPerDay();
        }

        $factor = min(1.0, $recentMinutes / 90.0); // starter (~90') full gain, spezzone less
        return self::matchGainPerDay() * $factor;
    }

    /**
     * The whole daily condition delta. Issue #123 (Sergio's decision): the floor holds for
     * everyone, so below FLOOR a benched player climbs back slowly, at the bench rate, instead
     * of decaying further. Injured players never reach this (the daily job skips them).
     */
    public static function dailyDelta(int $condition, int $recentMinutes, float $trainingDelta): float
    {
        $residual = $trainingDelta * self::trainingResidualWeight();
        if ($recentMinutes < self::MIN_MINUTES && $condition < self::FLOOR) {
            return self::benchDecayPerDay() + max(0.0, $residual);
        }

        return $residual + self::rhythmDelta($recentMinutes);
    }

    /** Apply a gain step: the bench climb stops at FLOOR, playing reaches CEILING. */
    public static function applyGain(int $before, int $step, int $recentMinutes): int
    {
        $cap = ($recentMinutes < self::MIN_MINUTES && $before < self::FLOOR) ? self::FLOOR : self::CEILING;

        return min($cap, $before + max(0, $step));
    }

    /**
     * Apply a decay step: from FLOOR or above it stops at FLOOR; below FLOOR there is no further
     * decay (issue #123: before, a player under the floor kept dropping to 0). The clamp never
     * raises a value.
     */
    public static function clampDecay(int $before, int $after): int
    {
        if ($before >= self::FLOOR) {
            return max(self::FLOOR, $after);
        }

        return max(0, $before);
    }

    /**
     * Minutes each player played in the rhythm window, all match types.
     *
     * @param int[] $playerIds
     * @return array<int,int> player id => minutes (players with none are absent)
     */
    public static function recentMinutes(array $playerIds, int $now): array
    {
        $playerIds = array_values(array_filter(array_map('intval', $playerIds), static fn(int $id): bool => $id > 0));
        if ($playerIds === []) {
            return [];
        }

        $rows = (new \yii\db\Query())
            ->select(['ps.player_id', 'm' => 'COALESCE(SUM(ps.minutes_played), 0)'])
            ->from(['ps' => '{{%player_stat}}'])
            ->innerJoin(['f' => '{{%fixture}}'], 'f.id = ps.fixture_id')
            ->where(['ps.player_id' => $playerIds])
            ->andWhere(['>=', 'f.match_date', $now - (self::RHYTHM_WINDOW_DAYS * 86400)])
            ->groupBy(['ps.player_id'])
            ->all();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['player_id']] = (int) $row['m'];
        }

        return $out;
    }

    private static function floatEnv(string $key, float $default): float
    {
        $raw = trim((string) getenv($key));

        return ($raw !== '' && is_numeric($raw)) ? (float) $raw : $default;
    }
}
