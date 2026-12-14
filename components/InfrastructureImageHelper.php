<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0239 — per-level infrastructure visuals, generated procedurally as inline SVG.
 *
 * No static image assets and no external image service: the picture is drawn from the level,
 * so it always exists (no missing-file fallback) and scales indefinitely — essential/spare at
 * low levels, richer and more elegant toward the top. Theme-aware: uses CSS custom properties
 * (var(--gold), var(--border), …) which inline SVG inherits from the page.
 */
final class InfrastructureImageHelper
{
    /** Accent colour per infrastructure type (falls back to gold). */
    private const TYPE_ACCENT = [
        'medical_center'  => '#ef4444',
        'physio_room'     => '#22c55e',
        'training_fields' => '#16a34a',
        'performance_lab' => '#3b82f6',
        'academy_support' => '#a855f7',
        'media_room'      => '#f59e0b',
    ];

    /**
     * Stadium seen from a 3/4 view. Stands grow taller with the level; floodlights, roof, a big
     * screen and gold trim appear as it climbs.
     */
    public static function stadiumSvg(int $level, ?int $capacity = null): string
    {
        $lvl = max(1, $level);
        $standH = 10 + min(5, $lvl) * 4;            // stand height grows with level
        $roof = $lvl >= 4;
        $lights = $lvl >= 3;
        $screen = $lvl >= 5;
        $trim = $lvl >= 6 ? 'var(--gold)' : 'var(--border)';

        $parts = [];
        $parts[] = '<svg viewBox="0 0 240 140" width="100%" role="img" aria-label="Stadium level ' . $lvl . '" style="max-width:100%;height:auto">';
        // outer bowl
        $parts[] = '<ellipse cx="120" cy="86" rx="112" ry="46" fill="rgba(255,255,255,.03)" stroke="' . $trim . '" stroke-width="1.5"/>';
        // stands ring (four bands)
        $parts[] = '<ellipse cx="120" cy="86" rx="104" ry="' . (40 + 0) . '" fill="none" stroke="rgba(255,255,255,.10)" stroke-width="' . $standH . '"/>';
        if ($lvl >= 2) {
            $parts[] = '<ellipse cx="120" cy="86" rx="104" ry="40" fill="none" stroke="rgba(255,255,255,.06)" stroke-width="' . ($standH + 6) . '" stroke-dasharray="3 4"/>';
        }
        // pitch
        $parts[] = '<ellipse cx="120" cy="86" rx="70" ry="26" fill="#15803d"/>';
        $parts[] = '<ellipse cx="120" cy="86" rx="70" ry="26" fill="none" stroke="rgba(255,255,255,.35)" stroke-width="1"/>';
        $parts[] = '<line x1="120" y1="60" x2="120" y2="112" stroke="rgba(255,255,255,.30)" stroke-width="1"/>';
        $parts[] = '<circle cx="120" cy="86" r="9" fill="none" stroke="rgba(255,255,255,.30)" stroke-width="1"/>';
        // roof arc over the main stand
        if ($roof) {
            $parts[] = '<path d="M20 78 Q120 40 220 78" fill="none" stroke="' . $trim . '" stroke-width="2.5" opacity=".8"/>';
        }
        // floodlights
        if ($lights) {
            foreach ([[26, 52], [214, 52], [40, 118], [200, 118]] as [$x, $y]) {
                $parts[] = '<line x1="' . $x . '" y1="' . $y . '" x2="' . $x . '" y2="' . ($y - 20) . '" stroke="var(--border)" stroke-width="1.5"/>';
                $parts[] = '<rect x="' . ($x - 6) . '" y="' . ($y - 26) . '" width="12" height="6" rx="1.5" fill="var(--gold)"/>';
            }
        }
        // big screen
        if ($screen) {
            $parts[] = '<rect x="150" y="44" width="26" height="15" rx="1.5" fill="#0f172a" stroke="var(--gold)" stroke-width="1"/>';
            $parts[] = '<line x1="163" y1="59" x2="163" y2="66" stroke="var(--border)" stroke-width="1.5"/>';
        }
        $parts[] = '</svg>';

        return implode('', $parts);
    }

    /**
     * A club facility. Level 0 = an empty plot (dashed). From level 1 it is a building whose
     * floors/windows grow with the level, topped by a type emblem and, at the max tier, a
     * rooftop flourish. The accent colour identifies the facility type.
     */
    public static function infraSvg(string $type, int $level, int $maxLevel = 5): string
    {
        $accent = self::TYPE_ACCENT[$type] ?? 'var(--gold)';
        $lvl = max(0, $level);
        $parts = [];
        $parts[] = '<svg viewBox="0 0 120 120" width="100%" role="img" aria-label="' . htmlspecialchars($type, ENT_QUOTES) . ' level ' . $lvl . '" style="max-width:100%;height:auto">';
        // ground line
        $parts[] = '<line x1="12" y1="104" x2="108" y2="104" stroke="var(--border)" stroke-width="1.5"/>';

        if ($lvl <= 0) {
            // empty plot
            $parts[] = '<rect x="30" y="70" width="60" height="34" rx="3" fill="rgba(255,255,255,.02)" stroke="var(--border)" stroke-width="1.5" stroke-dasharray="4 4"/>';
            $parts[] = '<line x1="60" y1="80" x2="60" y2="94" stroke="var(--border)" stroke-width="2"/>';
            $parts[] = '<line x1="53" y1="87" x2="67" y2="87" stroke="var(--border)" stroke-width="2"/>';
            $parts[] = '</svg>';
            return implode('', $parts);
        }

        $floors = min(5, $lvl + 1);           // more floors with level
        $floorH = 15;
        $bodyH = $floors * $floorH;
        $topY = 104 - $bodyH;
        $bodyW = 56;
        $x = 32;

        // building body
        $parts[] = '<rect x="' . $x . '" y="' . $topY . '" width="' . $bodyW . '" height="' . $bodyH . '" rx="3" fill="rgba(255,255,255,.05)" stroke="' . $accent . '" stroke-width="1.5"/>';
        // windows: rows = floors, cols grow slightly with level
        $cols = min(4, 2 + intdiv($lvl, 2));
        for ($r = 0; $r < $floors; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $wx = $x + 7 + $c * ((float) ($bodyW - 14) / max(1, $cols - 1 ?: 1));
                if ($cols === 1) {
                    $wx = $x + $bodyW / 2 - 3;
                }
                $wy = $topY + 5 + $r * $floorH;
                $parts[] = '<rect x="' . round($wx - 3, 1) . '" y="' . $wy . '" width="6" height="7" rx="1" fill="' . $accent . '" opacity="' . (0.35 + 0.1 * min(5, $lvl)) . '"/>';
            }
        }
        // type emblem on a roof plate
        $emX = $x + $bodyW / 2;
        $parts[] = '<circle cx="' . $emX . '" cy="' . ($topY - 9) . '" r="9" fill="var(--card-bg, #0f172a)" stroke="' . $accent . '" stroke-width="1.5"/>';
        $parts[] = self::emblem($type, (float) $emX, (float) ($topY - 9), $accent);
        // rooftop flourish at (near) max level
        if ($lvl >= max(3, $maxLevel)) {
            $parts[] = '<rect x="' . ($x + $bodyW - 12) . '" y="' . ($topY - 6) . '" width="3" height="6" fill="var(--gold)"/>';
            $parts[] = '<path d="M' . ($x + $bodyW - 9) . ' ' . ($topY - 6) . ' l6 2 l-6 2 z" fill="var(--gold)"/>';
        }
        $parts[] = '</svg>';

        return implode('', $parts);
    }

    /** Small type glyph centred at (cx, cy). */
    private static function emblem(string $type, float $cx, float $cy, string $accent): string
    {
        switch ($type) {
            case 'medical_center':
                return '<path d="M' . ($cx - 1.6) . ' ' . ($cy - 4) . ' h3.2 v2.4 h2.4 v3.2 h-2.4 v2.4 h-3.2 v-2.4 h-2.4 v-3.2 h2.4 z" fill="' . $accent . '"/>';
            case 'physio_room':
                return '<path d="M' . ($cx - 4) . ' ' . $cy . ' q4 -6 8 0 q-4 6 -8 0 z" fill="none" stroke="' . $accent . '" stroke-width="1.4"/>';
            case 'training_fields':
                return '<g stroke="' . $accent . '" stroke-width="1.2" fill="none"><rect x="' . ($cx - 4.5) . '" y="' . ($cy - 3) . '" width="9" height="6" rx="1"/><line x1="' . $cx . '" y1="' . ($cy - 3) . '" x2="' . $cx . '" y2="' . ($cy + 3) . '"/></g>';
            case 'performance_lab':
                return '<path d="M' . ($cx - 2) . ' ' . ($cy - 4) . ' v3 l-2.6 4 h9.2 l-2.6 -4 v-3 z" fill="none" stroke="' . $accent . '" stroke-width="1.3"/>';
            case 'academy_support':
                return '<path d="M' . $cx . ' ' . ($cy - 4) . ' l6 3 l-6 3 l-6 -3 z" fill="' . $accent . '"/>';
            case 'media_room':
                return '<g stroke="' . $accent . '" stroke-width="1.3" fill="none"><circle cx="' . $cx . '" cy="' . ($cy + 2) . '" r="1.6" fill="' . $accent . '"/><path d="M' . ($cx - 3) . ' ' . ($cy - 1) . ' q3 -3 6 0"/><path d="M' . ($cx - 5) . ' ' . ($cy - 3) . ' q5 -5 10 0"/></g>';
            default:
                return '<circle cx="' . $cx . '" cy="' . $cy . '" r="2" fill="' . $accent . '"/>';
        }
    }
}
