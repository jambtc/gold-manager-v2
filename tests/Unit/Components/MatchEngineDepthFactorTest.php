<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\components\StrengthProfileV2;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchState;

/**
 * SIP-0269 step 3: MatchEngine::departmentCounts() is the PHP fallback engine's own counter of
 * DF/MF/FW occupants, used by resolveTick() to pick the right depth factor for 'cn' at each of
 * its two read sites (midfield duel vs defense duel — see computeTeamTotals()'s own comment for
 * why 'cn' can't be pre-factored into $totals like the other 9 skill keys).
 */
final class MatchEngineDepthFactorTest extends \Codeception\Test\Unit
{
    public function testDepartmentCountsMatchesZoneRowMapping(): void
    {
        // row*10+lane ("current zone" encoding): row 2-4 => DF, row 8-10 => FW, else MF
        // (FormationStrengthHelper::expectedRoleForZone) — three DF, five MF, two FW.
        $zones = [32, 22, 42, 52, 62, 62, 72, 62, 92, 82];
        $formation = $this->formationWithZones($zones);

        $counts = $this->engine()->countDepartments($formation);

        $this->assertSame(3, $counts['DF']);
        $this->assertSame(5, $counts['MF']);
        $this->assertSame(2, $counts['FW']);
    }

    public function testDepartmentCountsIgnoresEmptySlotsAndBench(): void
    {
        // player_id = 0 (empty slot) must not be counted, matching computeTeamTotals()'s own
        // "!$slot->player" skip.
        $formation = new Formation();
        $formation->populateRelation('slots', [
            new FormationSlot(['zone' => 32, 'player_id' => 0]),
            new FormationSlot(['zone' => 62, 'player_id' => 11]),
        ]);

        $counts = $this->engine()->countDepartments($formation);

        $this->assertSame(0, $counts['DF']);
        $this->assertSame(1, $counts['MF']);
    }

    public function testDepartmentCountsDropsRedCardAndInjuryOccupants(): void
    {
        $formation = $this->formationWithZones([32, 62, 82]);
        $counts = $this->engine()->countDepartments($formation, [2 => true, 3 => true]);

        $this->assertSame(1, $counts['DF']);
        $this->assertSame(0, $counts['MF']);
        $this->assertSame(0, $counts['FW']);
    }

    public function testDepthAffectsOnlyContributingPlayers(): void
    {
        $engine = $this->engine();
        $this->assertSame(1.0, $engine->weightedFactor(1.1, 0, 500));
        $this->assertEqualsWithDelta(1.02, $engine->weightedFactor(1.1, 100, 500), 0.000001);
        $this->assertEqualsWithDelta(1.1, $engine->weightedFactor(1.1, 500, 500), 0.000001);
        $this->assertSame(1.0, $engine->weightedFactor(1.1, 100, 0));
    }

    public function testLiveDepthFollowsKickoffVersion(): void
    {
        $state = new class extends MatchState {
            public ?string $home_strength_profile = null;
            public ?string $away_strength_profile = null;
        };
        $engine = $this->engine();
        $state->home_strength_profile = '{"version":"2.2.0"}';
        $this->assertSame([], $engine->depthConfig($state, 'home')['department']);

        $state->home_strength_profile = '{"version":"2.3.0"}';
        $this->assertSame(StrengthProfileV2::config()['depth_factor'], $engine->depthConfig($state, 'home'));
        $state->home_strength_profile = null;
        $this->assertSame(StrengthProfileV2::config()['depth_factor'], $engine->depthConfig($state, 'home'));
    }

    public function testUnknownKickoffVersionFailsBeforePhpTick(): void
    {
        $state = new class extends MatchState {
            public ?string $home_strength_profile = '{"version":"9.0.0"}';
        };
        $this->expectException(\RuntimeException::class);
        $this->engine()->depthConfig($state, 'home');
    }

    public function testDepartmentCountsOfNullFormationIsAllZero(): void
    {
        $counts = $this->engine()->countDepartments(null);

        $this->assertSame(['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 0], $counts);
    }

    /**
     * SIP-0269's own contract property (StrengthProfileV2Test has the PHP-side equivalent):
     * F(reference) = 1 exactly regardless of alpha. r_MF/r_DF = 4 in the shared contract, so
     * exactly 4 occupants must leave the depth factor at a neutral 1.0.
     */
    public function testDepthFactorIsNeutralAtTheSharedReferenceCount(): void
    {
        $config = StrengthProfileV2::config()['depth_factor']['department'];
        $this->assertSame(1.0, StrengthProfileV2::depthFactor($config['MF'], 4));
        $this->assertSame(1.0, StrengthProfileV2::depthFactor($config['DF'], 4));
    }

    /**
     * @param list<int> $zones
     */
    private function formationWithZones(array $zones): Formation
    {
        $slots = [];
        foreach ($zones as $i => $zone) {
            $slots[] = new FormationSlot(['zone' => $zone, 'player_id' => $i + 1]);
        }
        $formation = new Formation();
        $formation->populateRelation('slots', $slots);
        return $formation;
    }

    private function engine(): object
    {
        return new class extends MatchEngine {
            public function countDepartments(?Formation $formation, array $unavailable = []): array
            {
                return $this->departmentCounts($formation, $unavailable);
            }

            public function weightedFactor(float $factor, int $part, int $total): float
            {
                return self::contributionDepthFactor($factor, $part, $total);
            }

            public function depthConfig(MatchState $state, string $side): array
            {
                return $this->depthConfigForMatch($state, $side);
            }
        };
    }
}
