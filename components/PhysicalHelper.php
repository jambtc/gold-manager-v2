<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0073: Physical attribute helpers shared by MatchEngine, training, and seeding.
 *
 * Go parity: formulas here MUST be mirrored in worker-go/engine/match.go (physicalFitnessMod).
 */
final class PhysicalHelper
{
    /** Reference BMI (optimal) per canonical position group. */
    private const REF_BMI = [
        'GK' => 24.0,
        'DF' => 23.5,
        'MF' => 22.5,
        'WG' => 21.5,
        'FW' => 22.0,
    ];

    /** Height/weight generation ranges [min, max] per position. */
    private const HEIGHT_RANGE = [
        'GK' => [183, 198],
        'DF' => [178, 194],
        'MF' => [170, 183],
        'WG' => [170, 185],
        'FW' => [170, 188],
    ];

    private const WEIGHT_RANGE = [
        'GK' => [78, 95],
        'DF' => [75, 90],
        'MF' => [65, 80],
        'WG' => [65, 80],
        'FW' => [65, 82],
    ];

    /** Minimum GK height for zero penalty. Below this, skill_po is penalised. */
    private const GK_MIN_HEIGHT = 183;

    private function __construct() {}

    /**
     * Physical Fitness Index: [0.92, 1.04].
     * PFI = 1.04 at optimal BMI; loses 0.02 per BMI unit of deviation.
     */
    public static function pfi(int $heightCm, int $weightKg, string $position): float
    {
        if ($heightCm <= 0) return 1.0;
        $bmi  = $weightKg / (($heightCm / 100.0) ** 2);
        $ref  = self::REF_BMI[self::group($position)] ?? 23.0;
        $dev  = abs($bmi - $ref);
        return max(0.92, min(1.04, 1.04 - $dev * 0.02));
    }

    /**
     * Average PFI for a set of players (pass arrays of height, weight, position).
     * Returns 1.0 if the list is empty.
     *
     * @param array<array{height_cm:int,weight_kg:int,position:string}> $players
     */
    public static function teamPfi(array $players): float
    {
        if (empty($players)) return 1.0;
        $sum = 0.0;
        foreach ($players as $p) {
            $sum += self::pfi((int)$p['height_cm'], (int)$p['weight_kg'], (string)$p['position']);
        }
        return $sum / count($players);
    }

    /**
     * GK height penalty applied to effective skill_po (not persisted).
     * Returns a non-negative integer to subtract.
     */
    public static function gkHeightPenalty(int $heightCm): int
    {
        return (int) max(0, (self::GK_MIN_HEIGHT - $heightCm) * 0.5);
    }

    /**
     * Training freshness extra cost when BMI deviates from optimal.
     * Returns a non-negative integer (extra points to subtract from freshnessDelta).
     * Only applied when the base freshnessDelta is already negative.
     */
    public static function trainingFatiguePenalty(int $heightCm, int $weightKg, string $position): int
    {
        if ($heightCm <= 0) return 0;
        $bmi = $weightKg / (($heightCm / 100.0) ** 2);
        $ref = self::REF_BMI[self::group($position)] ?? 23.0;
        $dev = abs($bmi - $ref);
        if ($dev <= 1.5) return 0;
        return (int) min(2, floor($dev * 0.4));
    }

    /**
     * Physical-build modifier on SKILL growth (not decay).
     *
     * Taller/stronger players grow aerial & duel skills faster (heading, defence,
     * tackles, GK reach); shorter/lighter players grow technical skills faster
     * (technique, dribbling/cross). Passing and playmaking are build-neutral.
     * Returns a multiplier in [0.85, 1.15] applied on top of the normal growth.
     *
     * @param string $stat one of the skill_* columns
     */
    public static function physicalSkillGrowthMod(int $heightCm, int $weightKg, string $stat): float
    {
        if ($heightCm <= 0) {
            return 1.0;
        }
        // Normalised build: ~ -1 (short 160cm) .. +1 (tall 200cm), 0 at 180cm.
        $h = max(-1.0, min(1.0, ($heightCm - 180) / 20.0));
        // Strength proxy from weight around a 75kg baseline (light .. heavy).
        $w = max(-1.0, min(1.0, ($weightKg - 75) / 20.0));
        $k = 0.15;

        $bias = match ($stat) {
            'skill_df' => $h,                 // defensive heading / aerial duels
            'skill_po' => $h,                 // goalkeeper reach
            'skill_cn' => ($h + $w) / 2.0,    // tackles: height + strength
            'skill_tr' => $h * 0.5,           // attacking headers help finishing
            'skill_tc' => -$h,                // technique favours agile builds
            'skill_cr' => -$h,                // dribbling/cross favours agile builds
            default    => 0.0,                // skill_pa, skill_rg: build-neutral
        };

        return max(0.85, min(1.15, 1.0 + $bias * $k));
    }

    /**
     * Physical-build modifier on TALENT growth speed.
     *
     * Build-dependent talents grow faster for the matching physique:
     * heading → tall, marking → tall+strong, dribbling → agile, speed → light.
     * Other talents are build-neutral. Returns a multiplier in [0.80, 1.20].
     */
    public static function physicalTalentGrowthMod(int $heightCm, int $weightKg, string $talentCode): float
    {
        if ($heightCm <= 0) {
            return 1.0;
        }
        $h = max(-1.0, min(1.0, ($heightCm - 180) / 20.0));
        $w = max(-1.0, min(1.0, ($weightKg - 75) / 20.0));
        $k = 0.20;

        $bias = match ($talentCode) {
            'colpo_di_testa' => $h,                // heading → taller grows faster
            'marcatura'      => ($h + $w) / 2.0,   // marking → tall + strong
            'dribbling'      => -$h,               // dribbling → agile/short
            'velocita'       => -$w,               // speed → lighter
            default          => 0.0,
        };

        return max(0.80, min(1.20, 1.0 + $bias * $k));
    }

    /**
     * Daily freshness delta — pure linear function of the GYM allocation only.
     *
     * gymLoad = alloc_forma + alloc_cond (shared cap 0..100):
     *   - 0   (rest)               → +10/day  (max recovery)
     *   - 100 (e.g. 50+50, 100+0)  →   0/day  (break-even)
     *
     * Independent of current freshness, tactics, coach, morale, character and BMI:
     * only the gym sliders move it. Mirrored 1:1 by the training-panel projection.
     */
    public static function dailyFreshnessDelta(int $gymLoad): int
    {
        $gymLoad = max(0, min(100, $gymLoad));
        return (int) round(10.0 - $gymLoad / 10.0);
    }

    /**
     * Physical training load. Team tactical work never contributes to this value.
     */
    public static function physicalTrainingLoad(int $gymLoad): int
    {
        return max(0, min(100, $gymLoad));
    }

    /**
     * SIP-0209 #4: daily probability (0..1) that a player picks up a training
     * injury, driven purely by GYM intensity and mitigated by the physio.
     * No risk at or below half load; ramps linearly to 3%/day at full load.
     *
     * @param int   $physicalLoad     0..100 physical gym intensity.
     * @param float $physioPrevention 0..1 mitigation from the physio room.
     */
    public static function trainingInjuryRisk(int $physicalLoad, float $physioPrevention = 0.0): float
    {
        $load = max(0, min(100, $physicalLoad));
        $over = $load - 50;
        if ($over <= 0) {
            return 0.0;
        }
        $risk = ($over / 50.0) * 0.03;
        $mitigation = max(0.0, min(1.0, $physioPrevention));
        return max(0.0, $risk * (1.0 - $mitigation));
    }

    /** Random height (cm) for a position. */
    public static function randomHeight(string $position): int
    {
        [$min, $max] = self::HEIGHT_RANGE[self::group($position)] ?? [170, 190];
        return random_int($min, $max);
    }

    /** Random weight (kg) for a position. */
    public static function randomWeight(string $position): int
    {
        [$min, $max] = self::WEIGHT_RANGE[self::group($position)] ?? [65, 85];
        return random_int($min, $max);
    }

    public static function bmi(int $heightCm, int $weightKg): float
    {
        if ($heightCm <= 0) return 0.0;
        return round($weightKg / (($heightCm / 100.0) ** 2), 1);
    }

    private static function group(string $position): string
    {
        $p = strtoupper(trim($position));
        if ($p === 'GK' || $p === 'PO') return 'GK';
        if (in_array($p, ['DF', 'DS', 'DD', 'DC', 'D'], true)) return 'DF';
        if (in_array($p, ['MF', 'CS', 'CD', 'CC', 'C'], true)) return 'MF';
        if ($p === 'WG') return 'WG';
        return 'FW';
    }
}
