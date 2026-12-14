<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;

/**
 * SIP-0144: Normalised position-fit percentage for the formation view.
 *
 * fit_percent = ((current - min) / (max - min)) * 100
 * clamped 0..100; returns 100 when max == min.
 */
final class PlayerPositionFitHelper
{
    /** Display zones used for the fit range calculation (all valid field cells). */
    private static function allDisplayZones(): array
    {
        static $zones = null;
        if ($zones === null) {
            $zones = array_merge(range(1, 63), [PitchZoneHelper::DISPLAY_GK_ZONE]);
        }
        return $zones;
    }

    /**
     * Compute fit data for a player placed in a given display zone.
     *
     * @return array{percent:int, current:float, min:float, max:float, best_zone:int}
     */
    public static function fitData(Player $player, int $displayZone): array
    {
        $scores   = [];
        $bestZone = $displayZone;

        foreach (self::allDisplayZones() as $dz) {
            $ez          = PitchZoneHelper::normalizeDisplayZone($dz);
            $scores[$dz] = $player->getOverallForPosition($ez);
        }

        $min     = min($scores);
        $max     = max($scores);
        $current = $scores[$displayZone] ?? $player->getOverallForPosition(
            PitchZoneHelper::normalizeDisplayZone($displayZone)
        );

        foreach ($scores as $dz => $sc) {
            if ($sc >= $scores[$bestZone]) {
                $bestZone = $dz;
            }
        }

        $range   = $max - $min;
        $percent = $range > 0
            ? (int) max(0, min(100, round(($current - $min) / $range * 100)))
            : 100;

        return [
            'percent'   => $percent,
            'current'   => round($current, 1),
            'min'       => round($min, 1),
            'max'       => round($max, 1),
            'best_zone' => $bestZone,
        ];
    }

    /** Convenience shortcut returning only the 0-100 integer. */
    public static function fitPercent(Player $player, int $displayZone): int
    {
        return self::fitData($player, $displayZone)['percent'];
    }

    /**
     * Build a map of playerId → fitData for all players in the given
     * zone → player association. Computed once per request.
     *
     * @param array<int,\app\models\FormationSlot> $activeSlots  displayZone → slot
     * @return array<int,array>  playerId → fitData array
     */
    public static function buildFitMap(array $activeSlots): array
    {
        $map = [];
        foreach ($activeSlots as $displayZone => $slot) {
            if (!$slot->player) {
                continue;
            }
            $pid = (int) $slot->player_id;
            if (!isset($map[$pid])) {
                $map[$pid] = self::fitData($slot->player, (int) $displayZone);
            }
        }
        return $map;
    }
}
