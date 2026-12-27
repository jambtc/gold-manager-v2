<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;

/**
 * SIP-0157 — Seasonal Time Scale, Aging and Growth Governance.
 *
 * Single source of truth for two season-wide constants:
 *   - seasonDays(): canonical length of one game season in real days.
 *   - dailyTrainingScale(): per-day growth multiplier used in training + forecast.
 *
 * 1 game season == 1 sporting year.  All growth, aging and forecast logic MUST
 * use these helpers instead of real calendar intervals.
 */
class SeasonHelper
{
    private const DEFAULT_SEASON_DAYS          = 90;
    private const DEFAULT_DAILY_TRAINING_SCALE = 1.0 / 3.0;

    /**
     * Wage model: season salary is split into 12 equal pay slices and
     * settled once every 7 real days (weekly pay period).
     */
    public const WAGE_PERIODS_PER_SEASON = 12;
    public const WAGE_PERIOD_DAYS        = 7;

    /**
     * Season key under which PHP stores training data (training_player, training_skill,
     * training_tactic*, and the training_log rows of the daily pass).
     *
     * Training settings carry over from one season to the next, so they live under one fixed
     * key. It used to be read as MIN(season) over all competitions, which is 1 only because
     * test/friendly competitions stay at season 1: an explicit constant keeps the same data
     * without depending on that.
     */
    public const TRAINING_STORAGE_SEASON = 1;

    /**
     * Current game season = highest LEAGUE season (min 1).
     *
     * SIP-0217 Fase B (§3/§4): the league is the season backbone — cups (SIP-0214) inherit
     * the league's season number, so anchoring on `type = league` is unambiguous and cannot
     * be perturbed by a cup competition created out of order. This is the single source of
     * truth; the previously-inline `type = league` query across controllers now calls here.
     */
    public static function currentLeagueSeason(): int
    {
        $season = (int) Competition::find()->where(['type' => 'league'])->max('season');
        return $season > 0 ? $season : 1;
    }

    /**
     * Single source of truth for season-scoped counters (e.g. SIP-0210 upgrades).
     *
     * SIP-0217 Fase B: unified onto the league backbone (was "highest non-friendly season").
     * Identical result today — no cups exist — and correct once they do, since cups share the
     * league's season number.
     */
    public static function currentSeason(): int
    {
        return self::currentLeagueSeason();
    }

    /**
     * Length of one full game season in real days.
     * Configurable via GM_SEASON_DAYS (range 30–365, default 90).
     */
    public static function seasonDays(): int
    {
        $raw = trim((string) getenv('GM_SEASON_DAYS'));
        if ($raw !== '' && ctype_digit($raw)) {
            $v = (int) $raw;
            if ($v >= 30 && $v <= 365) {
                return $v;
            }
        }
        return self::DEFAULT_SEASON_DAYS;
    }

    /**
     * Daily growth multiplier for skill / form / condition training.
     * Configurable via GM_TRAINING_DAILY_SCALE (range 0–2, default 1/3).
     *
     * Default calibration: alloc=100 over a 90-day season ≈ +30 pt raw delta.
     * With typical modifiers (ageMod * staffMod ≈ 0.8) that yields ~24 pt max.
     */
    public static function dailyTrainingScale(): float
    {
        $raw = trim((string) getenv('GM_TRAINING_DAILY_SCALE'));
        if ($raw !== '' && is_numeric($raw)) {
            $v = (float) $raw;
            if ($v > 0.0 && $v <= 2.0) {
                return $v;
            }
        }
        return self::DEFAULT_DAILY_TRAINING_SCALE;
    }

    /**
     * Per-pay-period share of a season total (Contract::salary, Staff::salary, ...):
     * 1/12 of the season figure, settled once every WAGE_PERIOD_DAYS (7) days.
     */
    public static function periodicWage(int $seasonTotal): int
    {
        return (int) round($seasonTotal / self::WAGE_PERIODS_PER_SEASON);
    }

    /**
     * True on the day wages are settled (Monday, once every WAGE_PERIOD_DAYS days).
     */
    public static function isWagePaymentDay(?int $timestamp = null): bool
    {
        return (int) date('N', $timestamp ?? time()) === 1;
    }
}
