<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FreeAgentGenerator;

/** SIP-0302: free agents are generated from their natural-role OVR, in three bands. */
final class FreeAgentGeneratorTest extends \Codeception\Test\Unit
{
    public function testBatchFollowsTheShares(): void
    {
        $counts = array_count_values(FreeAgentGenerator::bandsForBatch(100));

        $this->assertSame(40, $counts[FreeAgentGenerator::BAND_PROSPECT]);
        $this->assertSame(40, $counts[FreeAgentGenerator::BAND_READY]);
        $this->assertSame(20, $counts[FreeAgentGenerator::BAND_TOP]);
    }

    public function testSmallBatchesAlwaysHaveTheRequestedSize(): void
    {
        $this->assertSame([], FreeAgentGenerator::bandsForBatch(0));
        foreach ([1, 2, 3, 7, 33] as $size) {
            $this->assertCount($size, FreeAgentGenerator::bandsForBatch($size));
        }
    }

    public function testEveryPositionAndBandRespectsOvrAndAge(): void
    {
        foreach (FreeAgentGenerator::BANDS as $band => $spec) {
            foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $position) {
                for ($i = 0; $i < 60; $i++) {
                    $player = FreeAgentGenerator::build($position, $band);
                    $label = "$band $position";

                    $this->assertGreaterThanOrEqual($spec['ovr'][0], $player->getNaturalOverall(), $label);
                    $this->assertLessThanOrEqual($spec['ovr'][1], $player->getNaturalOverall(), $label);
                    $this->assertGreaterThanOrEqual($spec['age'][0], (int) $player->age, $label);
                    $this->assertLessThanOrEqual($spec['age'][1], (int) $player->age, $label);
                    $this->assertSame($position, $player->position);
                    $this->assertNull($player->team_id);
                }
            }
        }
    }
}
