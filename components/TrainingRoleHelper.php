<?php

declare(strict_types=1);

namespace app\components;

/**
 * Position-relevance weighting for individual-skill training.
 *
 * Without this, team-wide training allocations (training_skill.alloc_*)
 * apply at full rate to skill_* of every player regardless of role — e.g. a
 * high "Saves" (po) allocation, set for the goalkeeper, also grows a
 * midfielder's skill_po at full speed, eventually making it his best stat.
 *
 * Values are derived from PitchZoneHelper::FORMULA_2_COEFFS at each role's
 * natural zone (the same zones used by Player::getNaturalOverall()):
 * GK=10, DF=32, MF=62, WG=81, FW=92. Each row is normalized to the role's
 * strongest coefficient (=1.00) and floored at MIN_RELEVANCE so an
 * off-role skill still gets a minimal effect, never zero.
 *
 * skill_cp (set pieces) has no FORMULA_2_COEFFS entry: any outfield player
 * can be a set-piece taker, so it's full relevance outside goal.
 */
final class TrainingRoleHelper
{
    public const MIN_RELEVANCE = 0.15;

    /** @var array<string, array<string, float>> */
    private const RELEVANCE = [
        'GK' => [
            'skill_po' => 1.00, 'skill_df' => 0.15, 'skill_cn' => 0.15, 'skill_pa' => 0.15,
            'skill_rg' => 0.15, 'skill_cr' => 0.15, 'skill_tc' => 0.15, 'skill_tr' => 0.15, 'skill_cp' => 0.15,
        ],
        'DF' => [
            'skill_po' => 0.15, 'skill_df' => 0.86, 'skill_cn' => 1.00, 'skill_pa' => 0.44,
            'skill_rg' => 0.89, 'skill_cr' => 0.15, 'skill_tc' => 0.43, 'skill_tr' => 0.19, 'skill_cp' => 1.00,
        ],
        'MF' => [
            'skill_po' => 0.15, 'skill_df' => 0.46, 'skill_cn' => 0.50, 'skill_pa' => 0.66,
            'skill_rg' => 0.28, 'skill_cr' => 1.00, 'skill_tc' => 0.33, 'skill_tr' => 0.15, 'skill_cp' => 1.00,
        ],
        'WG' => [
            'skill_po' => 0.15, 'skill_df' => 0.15, 'skill_cn' => 0.21, 'skill_pa' => 0.75,
            'skill_rg' => 0.23, 'skill_cr' => 1.00, 'skill_tc' => 0.32, 'skill_tr' => 0.26, 'skill_cp' => 1.00,
        ],
        'FW' => [
            'skill_po' => 0.15, 'skill_df' => 0.15, 'skill_cn' => 0.28, 'skill_pa' => 0.48,
            'skill_rg' => 0.15, 'skill_cr' => 0.29, 'skill_tc' => 0.62, 'skill_tr' => 1.00, 'skill_cp' => 1.00,
        ],
    ];

    /**
     * Relevance multiplier (MIN_RELEVANCE..1.00) of a skill_* stat for the
     * given position. Unknown/blank positions fall back to MF, matching
     * Player::getNaturalOverall()'s default zone.
     */
    public static function relevance(string $stat, string $position): float
    {
        $position = strtoupper($position);
        $row = self::RELEVANCE[$position] ?? self::RELEVANCE['MF'];

        return $row[$stat] ?? self::MIN_RELEVANCE;
    }
}
