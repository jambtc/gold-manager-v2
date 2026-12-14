<?php

declare(strict_types=1);

namespace app\components;

use app\models\Team;

/**
 * SIP-0280 step 1: the ONE server-side resolver that turns two teams' crest colors into the kit
 * palette actually drawn on the pitch (2D jersey SVG and 3D sprite) — home always keeps its crest
 * colors; away keeps them too UNLESS they clash with home, in which case away switches to a
 * deterministic, non-green, high-contrast alternate. No randomness anywhere (same inputs -> same
 * output always), so a later snapshot (step 2) can freeze the raw crest pairs and re-resolve them
 * identically for a replay.
 *
 * Versioned (`CURRENT_VERSION` + a `$version` parameter on every public method) so a future change
 * to the thresholds/algorithm doesn't recolor a match that already froze its snapshot against an
 * older version — see SIP-0280 "Persistenza e comportamento storico".
 */
final class KitPaletteResolver
{
    public const CURRENT_VERSION = 2;

    // Historical grass reference retained for deterministic kit snapshots (resolver version 1).
    private const PITCH_GREEN = '#065F46';

    // Deterministic alternate-kit candidates, tried in this fixed order. No greens (SIP-0280
    // decision #3): the alternate must never risk blending into the pitch.
    private const ALT_PALETTE = [
        ['#1E3A8A', '#FACC15'], // navy / yellow
        ['#000000', '#FFFFFF'], // black / white
        ['#7C2D12', '#F97316'], // maroon / orange
        ['#581C87', '#E9D5FF'], // purple / lilac
        ['#0C4A6E', '#38BDF8'], // dark teal / sky blue
        ['#FFFFFF', '#1F2937'], // white / charcoal
    ];

    // Fixed goalkeeper kit candidates, tried in this order for home then away so the two GKs never
    // match each other either (SIP-0280 decision #4: GKs don't need to echo the crest).
    private const GK_PALETTE = [
        ['#4B5563', '#9CA3AF'], // grey
        ['#0E7490', '#67E8F9'], // teal
        ['#854D0E', '#FBBF24'], // amber/brown
    ];

    private const CLASH_DISTANCE = 90.0;   // below this redmean distance, two colors read as "the same"
    private const PAIR_CLASH_DISTANCE = 150.0; // below this summed distance, two kits read as "the same kit"

    /**
     * @return array{
     *   resolver_version:int,
     *   home: array{crest_left:string,crest_right:string,kit_left:string,kit_right:string,is_alternate:bool,number_color:string},
     *   away: array{crest_left:string,crest_right:string,kit_left:string,kit_right:string,is_alternate:bool,number_color:string},
     *   gk: array{home: array{body:string,shine:string,number_color:string}, away: array{body:string,shine:string,number_color:string}}
     * }
     */
    public static function resolve(
        ?string $homeLeft,
        ?string $homeRight,
        ?string $awayLeft,
        ?string $awayRight,
        int $version = self::CURRENT_VERSION
    ): array {
        // Retain old algorithms for frozen matches; unknown versions must not silently recolor.
        return match ($version) {
            1 => self::resolveV1($homeLeft, $homeRight, $awayLeft, $awayRight),
            2 => self::resolveV2($homeLeft, $homeRight, $awayLeft, $awayRight),
            default => throw new \InvalidArgumentException('Unsupported kit resolver version'),
        };
    }

    public static function supportsVersion(int $version): bool
    {
        return in_array($version, [1, 2], true);
    }

    private static function resolveV2(?string $hl, ?string $hr, ?string $al, ?string $ar): array
    {
        $result = self::resolveV1($hl, $hr, $al, $ar);
        $home = [$result['home']['crest_left'], $result['home']['crest_right']];
        $away = [$result['away']['crest_left'], $result['away']['crest_right']];
        $alternate = self::pairClash($home, $away) || self::fieldGreen($away[0]) || self::fieldGreen($away[1]);
        if ($alternate) { $away = self::mostSeparated(self::ALT_PALETTE, $home); }
        $result['resolver_version'] = 2;
        $result['away']['is_alternate'] = $alternate;
        $result['away']['kit_left'] = $away[0];
        $result['away']['kit_right'] = $away[1];
        $result['away']['number_color'] = self::numberColorFor($away[0]);
        $candidates = array_merge(self::GK_PALETTE, self::ALT_PALETTE,
            [['#DB2777', '#F9A8D4'], ['#FDE047', '#FEF9C3']]);
        $gkHome = self::mostSeparated($candidates, array_merge($home, $away));
        $gkAway = self::mostSeparated($candidates, array_merge($home, $away, $gkHome));
        foreach (['home' => $gkHome, 'away' => $gkAway] as $side => $pair) {
            $result['gk'][$side] = ['body' => $pair[0], 'shine' => $pair[0], 'number_color' => self::numberColorFor($pair[0])];
        }
        return $result;
    }

    private static function fieldGreen(string $hex): bool
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        return ($g > $r + 20 && $g > $b + 20) || self::tooCloseToPitch($hex);
    }

    /** @param list<array{0:string,1:string}> $candidates @param list<string> $against @return array{0:string,1:string} */
    private static function mostSeparated(array $candidates, array $against): array
    {
        $best = $candidates[0]; $score = -1.0;
        foreach ($candidates as $pair) {
            if (self::fieldGreen($pair[0]) || self::fieldGreen($pair[1])) { continue; }
            $distance = INF;
            foreach ($pair as $color) {
                foreach (array_merge($against, ['#118F43', '#139447', '#065F46']) as $other) {
                    $distance = min($distance, self::colorDistance($color, $other));
                }
            }
            if ($distance > $score) { $best = $pair; $score = $distance; }
        }
        return $best;
    }

    public static function resolveForTeams(Team $home, Team $away, int $version = self::CURRENT_VERSION): array
    {
        return self::resolve($home->color_left, $home->color_right, $away->color_left, $away->color_right, $version);
    }

    private static function resolveV1(?string $homeLeft, ?string $homeRight, ?string $awayLeft, ?string $awayRight): array
    {
        $homePair = self::sanitizePair($homeLeft, $homeRight);
        $awayPair = self::sanitizePair($awayLeft, $awayRight);

        $isAlternate = self::pairClash($homePair, $awayPair);
        $awayKit = $isAlternate ? self::pickAlternate($homePair) : $awayPair;

        [$gkHome, $gkAway] = self::pickGoalkeeperKits($homePair, $awayKit);

        return [
            'resolver_version' => 1,
            'home' => [
                'crest_left'   => $homePair[0],
                'crest_right'  => $homePair[1],
                'kit_left'     => $homePair[0],
                'kit_right'    => $homePair[1],
                'is_alternate' => false,
                'number_color' => self::numberColorFor($homePair[0]),
            ],
            'away' => [
                'crest_left'   => $awayPair[0],
                'crest_right'  => $awayPair[1],
                'kit_left'     => $awayKit[0],
                'kit_right'    => $awayKit[1],
                'is_alternate' => $isAlternate,
                'number_color' => self::numberColorFor($awayKit[0]),
            ],
            'gk' => [
                'home' => [
                    'body'         => $gkHome[0],
                    'shine'        => $gkHome[1],
                    'number_color' => self::numberColorFor($gkHome[0]),
                ],
                'away' => [
                    'body'         => $gkAway[0],
                    'shine'        => $gkAway[1],
                    'number_color' => self::numberColorFor($gkAway[0]),
                ],
            ],
        ];
    }

    // ── Sanitization ─────────────────────────────────────────────────────────────────────────

    /** @return array{0:string,1:string} */
    private static function sanitizePair(?string $left, ?string $right): array
    {
        $l = Team::sanitizeHexColor($left, Team::DEFAULT_COLOR_LEFT);
        $r = Team::sanitizeHexColor($right, Team::DEFAULT_COLOR_RIGHT);
        if ($l === $r) {
            // Same fallback-of-last-resort as Team::ensureUiColors(): never a flat single-colour pair.
            $r = $l === strtoupper(Team::DEFAULT_COLOR_RIGHT) ? strtoupper(Team::DEFAULT_COLOR_LEFT) : strtoupper(Team::DEFAULT_COLOR_RIGHT);
        }
        return [$l, $r];
    }

    // ── Color math ───────────────────────────────────────────────────────────────────────────

    /** @return array{0:int,1:int,2:int} */
    private static function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * "Redmean" weighted Euclidean distance — a cheap, well-known approximation of perceptual
     * colour difference (no external library needed). 0 = identical, ~765 = black vs white.
     */
    private static function colorDistance(string $a, string $b): float
    {
        [$r1, $g1, $b1] = self::hexToRgb($a);
        [$r2, $g2, $b2] = self::hexToRgb($b);
        $meanR = ($r1 + $r2) / 2.0;
        $dr = $r1 - $r2;
        $dg = $g1 - $g2;
        $db = $b1 - $b2;
        return sqrt((2 + $meanR / 256) * $dr * $dr + 4 * $dg * $dg + (2 + (255 - $meanR) / 256) * $db * $db);
    }

    private static function relativeLuminance(string $hex): float
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        $lin = static function (int $c): float {
            $c /= 255.0;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    }

    private static function contrastRatio(string $a, string $b): float
    {
        $la = self::relativeLuminance($a) + 0.05;
        $lb = self::relativeLuminance($b) + 0.05;
        return $la > $lb ? $la / $lb : $lb / $la;
    }

    private static function numberColorFor(string $bodyHex): string
    {
        return self::contrastRatio($bodyHex, '#FFFFFF') >= self::contrastRatio($bodyHex, '#111827')
            ? '#FFFFFF'
            : '#111827';
    }

    // ── Clash detection ──────────────────────────────────────────────────────────────────────

    /**
     * Two colour PAIRS clash when they read as the same kit under their best-matching alignment —
     * compared as unordered sets (SIP-0280 decision #2), so red/white vs white/red is a clash even
     * though position-by-position the colours are reversed, not equal.
     *
     * @param array{0:string,1:string} $a
     * @param array{0:string,1:string} $b
     */
    private static function pairClash(array $a, array $b): bool
    {
        $direct  = self::colorDistance($a[0], $b[0]) + self::colorDistance($a[1], $b[1]);
        $swapped = self::colorDistance($a[0], $b[1]) + self::colorDistance($a[1], $b[0]);
        return min($direct, $swapped) < self::PAIR_CLASH_DISTANCE;
    }

    private static function tooCloseToPitch(string $hex): bool
    {
        return self::colorDistance($hex, self::PITCH_GREEN) < self::CLASH_DISTANCE;
    }

    /**
     * First candidate (in fixed order) that doesn't clash with home and isn't pitch-green —
     * deterministic: same home pair always yields the same alternate.
     *
     * @param array{0:string,1:string} $homePair
     * @return array{0:string,1:string}
     */
    private static function pickAlternate(array $homePair): array
    {
        foreach (self::ALT_PALETTE as $candidate) {
            if (self::tooCloseToPitch($candidate[0]) || self::tooCloseToPitch($candidate[1])) {
                continue;
            }
            if (!self::pairClash($homePair, $candidate)) {
                return $candidate;
            }
        }
        // Unreachable in practice (the palette spans very different hues), but never leave the
        // resolver without a result: last candidate is the maximum-contrast black/white pair.
        return self::ALT_PALETTE[count(self::ALT_PALETTE) - 1];
    }

    /**
     * Two fixed GK kits, picked so neither matches the outfield kit on its own side, the other
     * GK, or the pitch — same deterministic ordered-candidate approach as pickAlternate().
     *
     * @param array{0:string,1:string} $homeKit
     * @param array{0:string,1:string} $awayKit
     * @return array{0:array{0:string,1:string},1:array{0:string,1:string}}
     */
    private static function pickGoalkeeperKits(array $homeKit, array $awayKit): array
    {
        $home = null;
        foreach (self::GK_PALETTE as $candidate) {
            if (self::pairClash($homeKit, $candidate)) {
                continue;
            }
            $home = $candidate;
            break;
        }
        $home = $home ?? self::GK_PALETTE[0];

        $away = null;
        foreach (self::GK_PALETTE as $candidate) {
            if ($candidate === $home) {
                continue;
            }
            if (self::pairClash($awayKit, $candidate) || self::pairClash($home, $candidate)) {
                continue;
            }
            $away = $candidate;
            break;
        }
        $away = $away ?? self::GK_PALETTE[1];

        return [$home, $away];
    }
}
