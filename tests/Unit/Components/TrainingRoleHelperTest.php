<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TrainingRoleHelper;

/**
 * Position-relevance weighting for skill training (see TrainingRoleHelper).
 *
 * Regression for: a midfielder's skill_po grew as fast as a goalkeeper's
 * because training allocations applied at full rate regardless of role.
 */
final class TrainingRoleHelperTest extends \Codeception\Test\Unit
{
    public function testPrimarySkillIsFullRelevanceForEachRole(): void
    {
        $primary = [
            'GK' => 'skill_po',
            'DF' => 'skill_cn',
            'MF' => 'skill_cr',
            'WG' => 'skill_cr',
            'FW' => 'skill_tr',
        ];

        foreach ($primary as $position => $stat) {
            $this->assertEqualsWithDelta(
                1.00,
                TrainingRoleHelper::relevance($stat, $position),
                0.0001,
                "$stat should be full relevance for $position"
            );
        }
    }

    public function testSavesAreMinimalForOutfieldRoles(): void
    {
        foreach (['DF', 'MF', 'WG', 'FW'] as $position) {
            $this->assertEqualsWithDelta(
                TrainingRoleHelper::MIN_RELEVANCE,
                TrainingRoleHelper::relevance('skill_po', $position),
                0.0001,
                "skill_po should be at MIN_RELEVANCE for $position"
            );
        }
    }

    public function testGoalkeeperOffRoleSkillsAreMinimal(): void
    {
        foreach (['skill_df', 'skill_cn', 'skill_pa', 'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr'] as $stat) {
            $this->assertEqualsWithDelta(
                TrainingRoleHelper::MIN_RELEVANCE,
                TrainingRoleHelper::relevance($stat, 'GK'),
                0.0001,
                "$stat should be at MIN_RELEVANCE for GK"
            );
        }
    }

    public function testRelevanceNeverBelowMinimum(): void
    {
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $position) {
            foreach (['skill_po', 'skill_df', 'skill_cn', 'skill_pa', 'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr', 'skill_cp'] as $stat) {
                $this->assertGreaterThanOrEqual(
                    TrainingRoleHelper::MIN_RELEVANCE,
                    TrainingRoleHelper::relevance($stat, $position),
                    "$stat for $position must be >= MIN_RELEVANCE"
                );
                $this->assertLessThanOrEqual(1.00, TrainingRoleHelper::relevance($stat, $position));
            }
        }
    }

    public function testUnknownPositionFallsBackToMidfielder(): void
    {
        $this->assertEqualsWithDelta(
            TrainingRoleHelper::relevance('skill_cr', 'MF'),
            TrainingRoleHelper::relevance('skill_cr', ''),
            0.0001
        );
    }

    public function testSetPiecesAreFullRelevanceOutfieldOnly(): void
    {
        foreach (['DF', 'MF', 'WG', 'FW'] as $position) {
            $this->assertEqualsWithDelta(1.00, TrainingRoleHelper::relevance('skill_cp', $position), 0.0001);
        }
        $this->assertEqualsWithDelta(TrainingRoleHelper::MIN_RELEVANCE, TrainingRoleHelper::relevance('skill_cp', 'GK'), 0.0001);
    }
}
