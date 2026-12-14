<?php

declare(strict_types=1);

namespace app\components;

use app\models\Staff;

/**
 * SIP-0211 Part B — central access to a team's head-coach trait and its passive
 * gameplay modifiers. Impact is deliberately MEDIUM (help management without
 * replacing squad/tactics). Applies to human AND CPU teams (passive effects).
 */
class CoachTraitService
{
    /** @var array<int,?string> per-request cache: team_id → trait (or null) */
    private static array $cache = [];

    public static function headCoach(int $teamId): ?Staff
    {
        return Staff::findOne(['team_id' => $teamId, 'role' => Staff::ROLE_HEAD_COACH]);
    }

    /** The head coach's trait for this team, or null. Cached per request. */
    public static function teamTrait(int $teamId): ?string
    {
        if (array_key_exists($teamId, self::$cache)) {
            return self::$cache[$teamId];
        }
        $coach = self::headCoach($teamId);
        $trait = $coach && $coach->trait !== '' ? (string) $coach->trait : null;
        return self::$cache[$teamId] = ($trait !== '' ? $trait : null);
    }

    public static function hasTrait(int $teamId, string $trait): bool
    {
        return self::teamTrait($teamId) === $trait;
    }

    /** Training injury-risk multiplier: Fitness Guru halves it. */
    public static function trainingInjuryMultiplier(?string $trait): float
    {
        return $trait === Staff::TRAIT_FITNESS_GURU ? 0.5 : 1.0;
    }

    /** Dressing-room Leader cancels the bench morale-decay penalty. */
    public static function keepsBenchMorale(?string $trait): bool
    {
        return $trait === Staff::TRAIT_DRESSING_ROOM;
    }

    /** Tactician speeds up tactical training (+15%). */
    public static function tacticTrainingMultiplier(?string $trait): float
    {
        return $trait === Staff::TRAIT_TACTICIAN ? 1.15 : 1.0;
    }

    /** Morale points granted to each player when the Motivator trait is used. */
    public const MOTIVATOR_MORALE = 4;

    /** Games the Motivator trait must cool down after use. */
    public const MOTIVATOR_COOLDOWN_GAMES = 3;

    /**
     * Does this result earn a Rest Day?
     *
     * SIP-0211: the rule lives here because it has two callers — the Go engine grants it at
     * full time, this app grants it on the training cycle — and they had drifted apart. The
     * Go refused friendlies; the training cycle did not, so a friendly win kept re-granting
     * the rest every night, right after the same cycle had consumed it. The button came back
     * every morning. Keep this in step with `match.go` (rest-day availability at full time).
     */
    public static function earnsRestDay(?string $trait, bool $won, bool $isFriendly): bool
    {
        return $trait === Staff::TRAIT_REST_DAY && $won && !$isFriendly;
    }

    public static function invalidate(): void
    {
        self::$cache = [];
    }
}
