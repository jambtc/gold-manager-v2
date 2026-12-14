<?php

declare(strict_types=1);

namespace app\components;

use RuntimeException;

/**
 * Pure StrengthProfile v2 evaluator. Callers provide normalized slot data;
 * database access, tactics and live commands stay outside this class.
 */
final class StrengthProfileV2
{
    private static ?array $config = null;

    /**
     * @return array<string,mixed>
     */
    public static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $path = dirname(__DIR__) . '/resources/strength/strength-profile-v2.json';
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Unable to read StrengthProfile v2 contract.');
        }

        self::$config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return self::$config;
    }

    /**
     * @param array<int,array{
     *   player_role:string,
     *   expected_role:string,
     *   lane:string,
     *   foot:string,
     *   skills:array<string,int|float>,
     *   form:int|float,
     *   freshness:int|float,
     *   condition:int|float,
     *   quadrant_bonus?:int|float,
     *   cell_bonus?:int|float
     * }> $slots
     * @return array<string,mixed>
     */
    public static function evaluate(array $slots, bool $live = true, ?array $staffProfile = null, string $style = 'balanced'): array
    {
        $config = self::config();
        $staff = self::normalizeStaffProfile($staffProfile);
        $departmentScores = ['GK' => [], 'DF' => [], 'MF' => [], 'FW' => []];
        $laneScores = [
            'DF' => ['L' => [], 'C' => [], 'R' => []],
            'MF' => ['L' => [], 'C' => [], 'R' => []],
            'FW' => ['L' => [], 'C' => [], 'R' => []],
        ];
        $shotScores = [];
        $crossScores = [];
        $starters = 0;

        foreach ($slots as $slot) {
            $expectedRole = strtoupper((string) ($slot['expected_role'] ?? ''));
            if (!isset($departmentScores[$expectedRole])) {
                continue;
            }
            $breakdown = self::slotBreakdown($slot, $live, $staff, $style);
            $lane = $breakdown['lane'];
            $skills = (array) ($slot['skills'] ?? []);
            $roleFit = $breakdown['role_fit'];
            // Shot/cross below must carry the same factors as the main score, or a winger's
            // crossing would ignore the lane he is on, and a striker's shot would ignore that
            // the whole team is parked in defence.
            $laneFit = $breakdown['lane_fit'] * $breakdown['lane_role_fit'];
            $experience = $breakdown['experience'];
            $readiness = $breakdown['readiness'] * $breakdown['style_fit'];
            $staffMultiplier = $breakdown['staff_multiplier'];

            $score = $breakdown['score'];
            $departmentScores[$expectedRole][] = $score;
            if ($expectedRole !== 'GK') {
                $laneScores[$expectedRole][$lane][] = $score;
            }

            if ($expectedRole === 'MF' || $expectedRole === 'FW') {
                $shotBase = self::weightedSkill($config, 'SHOT', $skills);
                $shotScores[] = self::clamp(
                    $config,
                    (($shotBase * $roleFit * $laneFit) + $experience) * $staffMultiplier * $readiness
                );
                $crossBase = self::weightedSkill($config, 'CROSS', $skills);
                $crossScores[] = self::clamp(
                    $config,
                    (($crossBase * $roleFit * $laneFit) + $experience) * $staffMultiplier * $readiness
                );
            }
            $starters++;
        }

        // SIP-0269: quality (Q, plain average) and depth (F, numerical-superiority factor) are two
        // separate views of the same occupants, multiplied once into the effective value (E) that
        // def/mid/att/overall consume. GK stays a pure average — no depth factor exists for it.
        $empty = (float) $config['empty_department'];
        $departments = [];
        $departmentDepth = [];
        foreach ($departmentScores as $role => $values) {
            $n = count($values);
            $quality = self::average($values, $empty);
            if ($role === 'GK' || $n === 0) {
                // n=0 keeps the explicit empty-department fallback untouched (no power applied).
                $departments[$role] = $quality;
                $departmentDepth[$role] = ['count' => $n, 'quality' => $quality, 'factor' => 1.0, 'effective' => $quality];
                continue;
            }
            $factor = self::depthFactor($config['depth_factor']['department'][$role] ?? null, $n);
            $effective = self::clamp($config, $quality * $factor);
            $departments[$role] = $effective;
            $departmentDepth[$role] = ['count' => $n, 'quality' => $quality, 'factor' => $factor, 'effective' => $effective];
        }

        // Lane quality/depth is computed from the lane's OWN raw scores, never derived from E_d
        // (department effective) or multiplied by the department factor — they are two views of the
        // same occupants consumed by different gates, not compounding modifiers (SIP-0269).
        $lanes = [];
        $laneDepth = [];
        foreach (['DF', 'MF', 'FW'] as $role) {
            $lanes[$role] = [];
            $laneDepth[$role] = [];
            // The empty-lane fallback derives from Q_d (raw department quality), not E_d: an empty
            // lane has no occupants of its own, so it must not inherit the department's numerical
            // bonus — that would invent a depth advantage nobody is actually providing.
            $laneFallback = self::clamp(
                $config,
                $departmentDepth[$role]['quality'] * (float) $config['empty_lane_factor']
            );
            foreach (['L', 'C', 'R'] as $lane) {
                $values = $laneScores[$role][$lane];
                $n = count($values);
                $key = strtolower($lane);
                if ($n === 0) {
                    $lanes[$role][$key] = $laneFallback;
                    $laneDepth[$role][$key] = ['count' => 0, 'quality' => $laneFallback, 'factor' => 1.0, 'effective' => $laneFallback];
                    continue;
                }
                $quality = self::average($values, $laneFallback);
                $group = $lane === 'C' ? 'center' : 'lateral';
                $factor = self::depthFactor($config['depth_factor']['lane'][$group] ?? null, $n);
                $effective = self::clamp($config, $quality * $factor);
                $lanes[$role][$key] = $effective;
                $laneDepth[$role][$key] = ['count' => $n, 'quality' => $quality, 'factor' => $factor, 'effective' => $effective];
            }
            $lanes[$role]['overall'] = $departments[$role];
        }

        $weighted = 0.0;
        foreach ((array) $config['overall_weights'] as $role => $weight) {
            $weighted += $departments[$role] * (float) $weight;
        }
        $occupancy = max(0.0, min(1.0, $starters / (float) $config['aggregation']['overall_occupancy_divisor']));

        return [
            'version' => (string) $config['version'],
            'mode' => $live ? 'live' : 'base',
            'starters' => $starters,
            'gk' => self::round($departments['GK']),
            'def' => self::roundMap($lanes['DF']),
            'mid' => self::roundMap($lanes['MF']),
            'att' => self::roundMap($lanes['FW']),
            'shot' => self::round($shotScores ? max($shotScores) : $departments['FW']),
            'cross' => self::round(self::average($crossScores, $empty)),
            'overall' => self::round($weighted * $occupancy),
            'staff' => $staff,
            // SIP-0269 diagnostic breakdown: def/mid/att above already carry the EFFECTIVE value
            // (quality * depth factor) — this exposes the two factors separately without changing
            // what the public fields mean. GK has no depth entry (factor is always 1.0, out of scope).
            'depth' => [
                'def' => self::depthDetailMap($departmentDepth['DF'], $laneDepth['DF']),
                'mid' => self::depthDetailMap($departmentDepth['MF'], $laneDepth['MF']),
                'att' => self::depthDetailMap($departmentDepth['FW'], $laneDepth['FW']),
            ],
        ];
    }

    /**
     * @param array{count:int,quality:float,factor:float,effective:float} $department
     * @param array<string,array{count:int,quality:float,factor:float,effective:float}> $lanes
     * @return array<string,mixed>
     */
    private static function depthDetailMap(array $department, array $lanes): array
    {
        $round3 = static fn(array $d): array => [
            'count' => $d['count'],
            'quality' => self::round($d['quality']),
            'depth_factor' => self::round($d['factor']),
            'effective' => self::round($d['effective']),
        ];
        $out = $round3($department);
        $out['lanes'] = [
            'l' => $round3($lanes['l']),
            'c' => $round3($lanes['c']),
            'r' => $round3($lanes['r']),
        ];
        return $out;
    }

    /**
     * F_d(n) = clamp((n / reference) ^ alpha, min, max) — numerical-superiority factor (SIP-0269).
     * F(reference) = 1 always, regardless of alpha; grows monotonically with n, with diminishing
     * marginal return per additional occupant. Missing config (e.g. GK, or an untuned lane group)
     * is a neutral no-op factor of 1.0, never a crash — this is a diagnostic/balance lever, not a
     * required contract field.
     *
     * Public (SIP-0269 step 3): the PHP fallback engine (MatchEngine::computeTeamTotals()) reuses
     * this same formula on its own department/lane occupant counts, instead of duplicating it.
     */
    public static function depthFactor(?array $params, int $n): float
    {
        if ($params === null || $n <= 0) {
            return 1.0;
        }
        $reference = (float) ($params['reference'] ?? 0.0);
        if ($reference <= 0.0) {
            return 1.0;
        }
        $alpha = (float) ($params['alpha'] ?? 0.0);
        $min = (float) ($params['min'] ?? 0.0);
        $max = (float) ($params['max'] ?? 10.0);
        $factor = ($n / $reference) ** $alpha;
        return max($min, min($max, $factor));
    }

    /**
     * Score of a single slot, broken into the factors that produced it.
     *
     * evaluate() itself goes through this method, so the UI can show exactly the number
     * the match engine uses instead of re-deriving it with a parallel formula (SIP-0215
     * phase 6). $staffProfile accepts either a raw profile or an already normalized one.
     *
     * @param array<string,mixed> $slot
     * @param array<string,mixed>|null $staffProfile
     * @return array{
     *   score:float, base:float, role_fit:float, lane_fit:float, lane_role_fit:float,
     *   style_fit:float, experience:float, readiness:float, staff_multiplier:float,
     *   lane:string, expected_role:string
     * }
     */
    public static function slotBreakdown(array $slot, bool $live = true, ?array $staffProfile = null, string $style = 'balanced'): array
    {
        $config = self::config();
        // Already normalized profiles are idempotent through normalizeStaffProfile().
        $staff = self::normalizeStaffProfile($staffProfile);

        $expectedRole = strtoupper((string) ($slot['expected_role'] ?? ''));
        $playerRole = strtoupper((string) ($slot['player_role'] ?? ''));
        $lane = strtoupper((string) ($slot['lane'] ?? 'C'));
        if (!in_array($lane, ['L', 'C', 'R'], true)) {
            $lane = 'C';
        }

        $skills = (array) ($slot['skills'] ?? []);
        $roleFit = self::roleFit($config, $expectedRole, $playerRole);
        $laneFit = self::laneFit($config, $lane, (string) ($slot['foot'] ?? ''), $playerRole);
        $laneRoleFit = self::laneRoleFit($config, $lane, $playerRole);
        $styleFit = self::styleFit($config, $style, $expectedRole);
        $experience = self::experienceBonus($config, $slot);
        $readiness = $live ? self::readiness($config, $slot) : 1.0;
        $staffMultiplier = 1.0 + (($staff['technical_percent'][$expectedRole] ?? 0.0) / 100.0);
        $base = self::weightedSkill($config, $expectedRole, $skills);

        return [
            'score' => self::clamp(
                $config,
                (($base * $roleFit * $laneFit * $laneRoleFit) + $experience) * $staffMultiplier * $readiness * $styleFit
            ),
            'base' => $base,
            'role_fit' => $roleFit,
            'lane_fit' => $laneFit,
            'lane_role_fit' => $laneRoleFit,
            'style_fit' => $styleFit,
            'experience' => $experience,
            'readiness' => $readiness,
            'staff_multiplier' => $staffMultiplier,
            'lane' => $lane,
            'expected_role' => $expectedRole,
        ];
    }

    private static function normalizeStaffProfile(?array $staffProfile): array
    {
        $technical = [];
        $gate = [];
        foreach (['GK', 'DF', 'MF', 'FW'] as $department) {
            $technical[$department] = self::round(max(0.0, min(
                (float) self::config()['staff']['technical_percent_cap'],
                (float) ($staffProfile['technical_percent'][$department] ?? 0.0)
            )));
            $gate[$department] = self::round(max(0.5, min(
                1.5,
                (float) ($staffProfile['gate'][$department] ?? 1.0)
            )));
        }

        $styles = array_keys(self::config()['staff']['coach_style_gate_at_efficiency_100']);
        $style = (string) ($staffProfile['coach_style'] ?? 'balanced');
        if (!in_array($style, $styles, true)) {
            $style = 'balanced';
        }

        return [
            'technical_percent' => $technical,
            'coach_style' => $style,
            'coach_efficiency' => self::round(max(0.0, min(
                100.0,
                (float) ($staffProfile['coach_efficiency'] ?? 0.0)
            ))),
            'gate' => $gate,
        ];
    }

    private static function weightedSkill(array $config, string $component, array $skills): float
    {
        $score = 0.0;
        foreach ((array) ($config['skill_weights'][$component] ?? []) as $skill => $weight) {
            $score += (float) ($skills[$skill] ?? 0) * (float) $weight;
        }
        return $score;
    }

    private static function roleFit(array $config, string $expectedRole, string $playerRole): float
    {
        return (float) ($config['role_fit'][$expectedRole][$playerRole] ?? 0.70);
    }

    /**
     * How well a ROLE suits a lane, regardless of foot (SIP-0215).
     *
     * Without this a winger was strictly dominated: the expected role of a cell comes from
     * its row alone, so a wing cell asked for a forward and a real forward outscored the
     * winger even out on the flank. Now each role has one area where it wins.
     *
     * Public so the auto-formation can rank slots by the same numbers the engine scores
     * with, instead of growing yet another lane formula of its own.
     */
    public static function laneRoleAffinity(string $lane, string $playerRole): float
    {
        return self::laneRoleFit(self::config(), strtoupper(trim($lane)), strtoupper(trim($playerRole)));
    }

    /**
     * Match style: how the chosen approach trades one department for another (SIP-0215).
     *
     * Applied here and nowhere else. No engine gate reads `formation.tactic`, so putting it
     * in the profile keeps the "apply every modifier once" rule intact — and makes the badge
     * move for a reason the match actually honours, which it never did before.
     */
    private static function styleFit(array $config, string $style, string $expectedRole): float
    {
        $style = trim($style) !== '' ? trim($style) : 'balanced';

        return (float) ($config['style_fit'][$style][$expectedRole] ?? 1.0);
    }

    private static function laneRoleFit(array $config, string $lane, string $playerRole): float
    {
        $group = $lane === 'C' ? 'center' : 'lateral';

        return (float) ($config['lane_role_fit'][$group][$playerRole] ?? 1.0);
    }

    private static function laneFit(array $config, string $lane, string $foot, string $playerRole): float
    {
        $foot = strtoupper(trim($foot));
        if (!in_array($foot, ['L', 'R', 'LR'], true)) {
            throw new \InvalidArgumentException('StrengthProfile v2 requires foot L, R or LR.');
        }
        if ($lane === 'C') {
            return (float) $config['lane_fit']['center'];
        }
        if ($foot === 'LR') {
            return (float) $config['lane_fit']['two_footed'];
        }
        $matching = ($lane === 'L' && $foot === 'L') || ($lane === 'R' && $foot === 'R');
        if ($matching) {
            return (float) $config['lane_fit']['matching_foot'];
        }
        if ($playerRole === 'WG') {
            return (float) $config['lane_fit']['inverted_winger'];
        }
        return (float) $config['lane_fit']['wrong_foot'];
    }

    private static function experienceBonus(array $config, array $slot): float
    {
        $quadrant = max(0.0, min(
            (float) $config['experience']['quadrant_input_cap'],
            (float) ($slot['quadrant_bonus'] ?? 0.0)
        ));
        $cell = max(0.0, min(
            (float) $config['experience']['cell_input_cap'],
            (float) ($slot['cell_bonus'] ?? 0.0)
        ));
        return ($quadrant + $cell) * (float) $config['experience']['additive_scale'];
    }

    private static function readiness(array $config, array $slot): float
    {
        $result = 1.0;
        foreach (['form', 'freshness', 'condition'] as $key) {
            $value = max(0.0, min(100.0, (float) ($slot[$key] ?? 0.0))) / 100.0;
            $result *= (float) $config['readiness'][$key]['floor']
                + ($value * (float) $config['readiness'][$key]['weight']);
        }
        return $result;
    }

    private static function average(array $values, float $fallback): float
    {
        return $values ? array_sum($values) / count($values) : $fallback;
    }

    private static function clamp(array $config, float $value): float
    {
        return max((float) $config['score_min'], min((float) $config['score_max'], $value));
    }

    private static function round(float $value): float
    {
        return round($value, 6);
    }

    private static function roundMap(array $values): array
    {
        return array_map(static fn(float $value): float => self::round($value), $values);
    }
}
