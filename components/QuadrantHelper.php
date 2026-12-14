<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0068 / SIP-0193: Maps pitch zones to/from the 10 canonical quadrants.
 *
 * Quadrants (7-column display grid):
 *   att_l (col 1-2)  att_c (col 3-4-5)  att_r (col 6-7)   display rows 1-3
 *   mid_l (col 1-2)  mid_c (col 3-4-5)  mid_r (col 6-7)   display rows 4-6
 *   def_l (col 1-2)  def_c (col 3-4-5)  def_r (col 6-7)   display rows 7-9
 *   gk (zone 64)
 */
final class QuadrantHelper
{
    public const ALL = [
        'gk',
        'def_l', 'def_c', 'def_r',
        'mid_l', 'mid_c', 'mid_r',
        'att_l', 'att_c', 'att_r',
    ];

    private function __construct()
    {
    }

    /**
     * Convert a zone (new engine zone or legacy display zone) to a quadrant string.
     */
    public static function zoneToQuadrant(int $zone): string
    {
        $coords = PitchZoneHelper::coords($zone);
        if ($coords['is_gk']) {
            return 'gk';
        }
        $row = $coords['row'];
        $lane = $coords['lane'];

        $band = match (true) {
            $row >= 2 && $row <= 4 => 'def',
            $row >= 5 && $row <= 7 => 'mid',
            default                => 'att',
        };

        $side = match ($lane) {
            1       => 'l',
            3       => 'r',
            default => 'c',
        };

        return $band . '_' . $side;
    }

    /**
     * Return the canonical new-zone list for a given quadrant.
     * Useful for display hints and heatmap coloring.
     *
     * @return int[]
     */
    public static function quadrantZones(string $quadrant): array
    {
        if ($quadrant === 'gk') {
            return [PitchZoneHelper::GK_ZONE];
        }

        [$band, $side] = explode('_', $quadrant, 2);

        $rows = match ($band) {
            'def'   => [2, 3, 4],
            'mid'   => [5, 6, 7],
            'att'   => [8, 9, 10],
            default => [],
        };

        $lanes = match ($side) {
            'l'     => [1],
            'r'     => [3],
            default => [2],
        };

        $zones = [];
        foreach ($rows as $row) {
            foreach ($lanes as $lane) {
                $zones[] = PitchZoneHelper::zone($row, $lane);
            }
        }
        return $zones;
    }

    /**
     * Return display zones (1-63/64) for a given quadrant.
     * Left quadrants cover cols 1-2, center cols 3-4-5, right cols 6-7.
     *
     * @return int[]
     */
    public static function quadrantDisplayZones(string $quadrant): array
    {
        if ($quadrant === 'gk') {
            return [PitchZoneHelper::DISPLAY_GK_ZONE];
        }

        [$band, $side] = explode('_', $quadrant, 2);

        $rows = match ($band) {
            'att'   => [1, 2, 3],
            'mid'   => [4, 5, 6],
            'def'   => [7, 8, 9],
            default => [],
        };

        $cols = match ($side) {
            'l'     => [1, 2],
            'r'     => [6, 7],
            default => [3, 4, 5],
        };

        $zones = [];
        foreach ($rows as $row) {
            foreach ($cols as $col) {
                $zones[] = ($row - 1) * 7 + $col;
            }
        }
        return $zones;
    }

    /**
     * Convert a display zone (1-63, 64=GK) to a quadrant string.
     */
    public static function displayZoneToQuadrant(int $displayZone): string
    {
        if ($displayZone === PitchZoneHelper::DISPLAY_GK_ZONE) {
            return 'gk';
        }
        if ($displayZone < 1 || $displayZone > 63) {
            return 'mid_c';
        }
        $row = intdiv($displayZone - 1, 7) + 1;
        $col = (($displayZone - 1) % 7) + 1;

        $band = match (true) {
            $row <= 3 => 'att',
            $row <= 6 => 'mid',
            default   => 'def',
        };

        $side = match (true) {
            $col <= 2 => 'l',
            $col >= 6 => 'r',
            default   => 'c',
        };

        return $band . '_' . $side;
    }

    /**
     * Return a human-readable label for a quadrant.
     */
    public static function label(string $quadrant): string
    {
        return match ($quadrant) {
            'gk'    => 'Portiere',
            'def_l' => 'Difesa sx',
            'def_c' => 'Difesa centro',
            'def_r' => 'Difesa dx',
            'mid_l' => 'Centrocampo sx',
            'mid_c' => 'Centrocampo centro',
            'mid_r' => 'Centrocampo dx',
            'att_l' => 'Attacco sx',
            'att_c' => 'Attacco centro',
            'att_r' => 'Attacco dx',
            default => $quadrant,
        };
    }
}
