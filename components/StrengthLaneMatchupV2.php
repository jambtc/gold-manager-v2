<?php

declare(strict_types=1);

namespace app\components;

/**
 * Pure lane matchup evaluator. It compares team-relative lanes, therefore the
 * opponent lane is always mirrored: L-R, C-C, R-L.
 */
final class StrengthLaneMatchupV2
{
    private const LANES = ['l', 'c', 'r'];
    private const MIRROR = ['l' => 'r', 'c' => 'c', 'r' => 'l'];

    /**
     * @param array<string,mixed> $attacker
     * @param array<string,mixed> $defender
     * @return array<string,mixed>
     */
    public static function evaluate(
        array $attacker,
        array $defender,
        string $focusTactic = '',
        float $focusLevel = 0.0
    ): array
    {
        $selectionWeights = self::selectionWeights($focusTactic, $focusLevel);
        $mid = self::compareBand(
            (array) ($attacker['mid'] ?? []),
            (array) ($defender['mid'] ?? []),
            true,
            $selectionWeights
        );

        return [
            'version' => (string) (StrengthProfileV2::config()['version'] ?? '2.0.0'),
            'mirror' => self::MIRROR,
            'mid' => $mid,
            'attack' => self::compareBand(
                (array) ($attacker['att'] ?? []),
                (array) ($defender['def'] ?? []),
                false,
                []
            ),
        ];
    }

    /**
     * @param array<string,mixed> $attackingBand
     * @param array<string,mixed> $defendingBand
     * @return array<string,array<string,float|string>>
     */
    private static function compareBand(
        array $attackingBand,
        array $defendingBand,
        bool $withSelection,
        array $selectionWeights
    ): array
    {
        $rows = [];
        $ratios = [];
        $ratioTotal = 0.0;
        foreach (self::LANES as $lane) {
            $mirror = self::MIRROR[$lane];
            $attacking = self::score($attackingBand[$lane] ?? null);
            $defending = self::score($defendingBand[$mirror] ?? null);
            $ratio = $attacking / $defending;
            $ratios[$lane] = $ratio * (float) ($selectionWeights[$lane] ?? 1.0);
            $rows[$lane] = [
                'defending_lane' => $mirror,
                'attacking' => self::round($attacking),
                'defending' => self::round($defending),
                'ratio' => self::round($ratio),
            ];
            $ratioTotal += $ratios[$lane];
        }

        if (!$withSelection) {
            return $rows;
        }

        $config = (array) (StrengthProfileV2::config()['lane_matchup'] ?? []);
        $floor = (float) ($config['selection_floor_percent'] ?? 20.0);
        $cap = (float) ($config['selection_cap_percent'] ?? 60.0);
        self::validateSelectionBounds($floor, $cap);
        $available = max(0.0, 100.0 - ($floor * count(self::LANES)));
        $allocated = 0.0;
        foreach (self::LANES as $index => $lane) {
            $probability = $index === count(self::LANES) - 1
                ? 100.0 - $allocated
                : $floor + ($available * ($ratios[$lane] / max(0.000001, $ratioTotal)));
            $probability = max($floor, min($cap, $probability));
            $rows[$lane]['selection_probability'] = self::round($probability);
            $allocated += $probability;
        }

        return $rows;
    }

    /** @return array{l:float,c:float,r:float} */
    private static function selectionWeights(string $focusTactic, float $focusLevel): array
    {
        $weights = ['l' => 1.0, 'c' => 1.0, 'r' => 1.0];
        $level = max(0.0, min(100.0, $focusLevel)) / 100.0;
        $config = (array) (StrengthProfileV2::config()['lane_matchup'] ?? []);

        if ($focusTactic === 'ampiezza_fasce') {
            $multiplier = 1.0 + ($level * (float) ($config['wing_focus_weight_percent'] ?? 7.0) / 100.0);
            $weights['l'] = $multiplier;
            $weights['r'] = $multiplier;
        } elseif ($focusTactic === 'attacco_centrale') {
            $weights['c'] = 1.0 + ($level * (float) ($config['central_focus_weight_percent'] ?? 8.0) / 100.0);
        }

        return $weights;
    }

    private static function validateSelectionBounds(float $floor, float $cap): void
    {
        $laneCount = count(self::LANES);
        if ($floor < 0.0 || ($floor * $laneCount) > 100.0 || $cap < $floor || $cap > 100.0) {
            throw new \DomainException('Invalid StrengthProfile v2 lane selection bounds.');
        }

        // One dominant lane must still absorb the residual after other lanes receive the floor.
        if ($cap < (100.0 - (($laneCount - 1) * $floor))) {
            throw new \DomainException('StrengthProfile v2 lane selection cap cannot preserve a 100% total.');
        }
    }

    private static function score(mixed $value): float
    {
        return max(1.0, min(99.0, (float) $value));
    }

    private static function round(float $value): float
    {
        return round($value, 6);
    }
}
