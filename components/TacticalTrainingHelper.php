<?php

declare(strict_types=1);

namespace app\components;

/**
 * Canonical team-level tactical training fields and marking formulas.
 */
final class TacticalTrainingHelper
{
    public const GROUP_CAP = 100;
    public const ORGANIZATION_BASE_MAINTENANCE = 15.0;
    public const ORGANIZATION_LEVEL_MAINTENANCE = 0.20;

    public const FOCUS_FIELDS = [
        'pressing',
        'contropiede',
        'possesso',
        'palla_bassa',
        'lancio_lungo',
        'catenaccio',
        'ampiezza_fasce',
        'attacco_centrale',
    ];

    public const ORGANIZATION_FIELDS = [
        'marcatura_uomo',
        'marcatura_zona',
        'fuorigioco',
    ];

    public const FIELDS = [
        ...self::FOCUS_FIELDS,
        ...self::ORGANIZATION_FIELDS,
    ];

    public const DEFAULT_LEVELS = [
        'pressing' => 30,
        'contropiede' => 20,
        'possesso' => 40,
        'palla_bassa' => 30,
        'lancio_lungo' => 20,
        'catenaccio' => 20,
        'ampiezza_fasce' => 0,
        'attacco_centrale' => 0,
        // Preserve pre-SIP-0248 marking behaviour until managers reallocate training.
        'marcatura_uomo' => 100,
        'marcatura_zona' => 100,
        'fuorigioco' => 10,
    ];

    public const DEFAULT_PLAN = [
        'pressing' => 15,
        'contropiede' => 15,
        'possesso' => 15,
        'palla_bassa' => 15,
        'lancio_lungo' => 10,
        'catenaccio' => 15,
        'ampiezza_fasce' => 8,
        'attacco_centrale' => 7,
        'marcatura_uomo' => 40,
        'marcatura_zona' => 40,
        'fuorigioco' => 20,
    ];

    /** @return array{focus:int,organization:int} */
    public static function planTotals(array $plan): array
    {
        return [
            'focus' => self::sumFields($plan, self::FOCUS_FIELDS),
            'organization' => self::sumFields($plan, self::ORGANIZATION_FIELDS),
        ];
    }

    /** @param list<string> $fields */
    private static function sumFields(array $plan, array $fields): int
    {
        $total = 0;
        foreach ($fields as $field) {
            $total += max(0, min(100, (int) ($plan[$field] ?? 0)));
        }
        return $total;
    }

    public static function organizationMaintenance(int|float $level): float
    {
        $level = max(0.0, min(100.0, (float) $level));
        return self::ORGANIZATION_BASE_MAINTENANCE
            + ($level * self::ORGANIZATION_LEVEL_MAINTENANCE);
    }

    /**
     * Signed expected daily level change for marking/offside organization.
     *
     * @return array{delta:float,limit:int,maintenance:float,phase:string}
     */
    public static function organizationDailyProgress(
        int $value,
        int $allocation,
        int $seasonDays,
        float $staffMod,
        float $seasonDecayAtZero = 50.0
    ): array {
        $value = max(0, min(100, $value));
        $allocation = max(0, min(100, $allocation));
        $seasonDays = max(1, $seasonDays);
        $maintenance = self::organizationMaintenance($value);
        $net = $allocation - $maintenance;

        if (abs($net) < 0.001) {
            return ['delta' => 0.0, 'limit' => $value, 'maintenance' => $maintenance, 'phase' => 'stable'];
        }

        if ($net < 0.0) {
            $delta = $value > 0
                ? -(max(0.0, $seasonDecayAtZero) / $seasonDays) * (abs($net) / $maintenance)
                : 0.0;
            return ['delta' => $delta, 'limit' => $value, 'maintenance' => $maintenance, 'phase' => 'decay'];
        }

        if ($value >= 100) {
            return ['delta' => 0.0, 'limit' => 100, 'maintenance' => $maintenance, 'phase' => 'mastery'];
        }

        if ($value < 30) {
            $phaseGainCap = 120.0;
            $phaseLimit = 30;
            $phase = 'base';
        } elseif ($value < 80) {
            $phaseGainCap = 75.0;
            $phaseLimit = 80;
            $phase = 'consolidation';
        } else {
            $phaseGainCap = 35.0;
            $phaseLimit = 100;
            $phase = 'mastery';
        }

        $surplusRatio = $net / max(1.0, 100.0 - $maintenance);
        $staffAdj = max(0.85, min(1.15, $staffMod));

        return [
            'delta' => ($phaseGainCap / $seasonDays) * $surplusRatio * $staffAdj,
            'limit' => $phaseLimit,
            'maintenance' => $maintenance,
            'phase' => $phase,
        ];
    }

    /**
     * Marking scheme multiplier for attacking lane L/C/R.
     * Level zero is neutral. Level 100 matches legacy PHP lane behaviour.
     */
    public static function markingMultiplier(string $marking, string $lane, int|float $level): float
    {
        $ratio = max(0.0, min(100.0, (float) $level)) / 100.0;
        $lane = strtoupper($lane);

        if ($marking === 'man') {
            $maxDelta = $lane === 'C' ? 0.10 : -0.04;
            return 1.0 + ($maxDelta * $ratio);
        }
        if ($marking === 'zone') {
            $maxDelta = $lane === 'C' ? 0.02 : 0.06;
            return 1.0 + ($maxDelta * $ratio);
        }
        return 1.0;
    }
}
