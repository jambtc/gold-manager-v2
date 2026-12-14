<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationAutoHelper;
use app\components\PitchZoneHelper;
use app\components\StrengthProfileV2;
use app\models\Player;

/**
 * SIP-0212: lane-aware scoring + optimal (non-greedy) line assignment.
 */
final class FormationLaneAssignmentTest extends \Codeception\Test\Unit
{
    private FormationAutoHelper $helper;
    private \ReflectionMethod $assign;

    protected function _before(): void
    {
        $this->helper = new FormationAutoHelper();
        $this->assign = new \ReflectionMethod($this->helper, 'optimalRoleAssignment');
        $this->assign->setAccessible(true);
    }

    private function zone(int $row, int $col): int
    {
        return ($row - 1) * 7 + $col;
    }

    private function player(int $id, string $foot): Player
    {
        $p = new Player();
        $p->id = $id;
        $p->foot = $foot;
        return $p;
    }

    private function laneFit(Player $player, int $displayZone): float
    {
        $lane = PitchZoneHelper::laneCode(PitchZoneHelper::normalizeDisplayZone($displayZone));
        $breakdown = StrengthProfileV2::slotBreakdown([
            'expected_role' => $displayZone === PitchZoneHelper::DISPLAY_GK_ZONE ? 'GK' : 'MF',
            'player_role' => $displayZone === PitchZoneHelper::DISPLAY_GK_ZONE ? 'GK' : 'MF',
            'lane' => $lane,
            'foot' => (string) $player->foot,
            'skills' => [
                'po' => 50, 'df' => 50, 'cn' => 50, 'pa' => 50,
                'rg' => 50, 'cr' => 50, 'tc' => 50, 'tr' => 50,
            ],
            'form' => 100,
            'freshness' => 100,
            'condition' => 100,
        ], true);

        return (float) $breakdown['lane_fit'];
    }

    // ── lane fit ──

    public function testLeftFootGetsBonusOnLeftLane(): void
    {
        $left = $this->zone(5, 2); // col 2 → lane L
        $this->assertSame('L', PitchZoneHelper::laneCode(PitchZoneHelper::normalizeDisplayZone($left)));
        $this->assertSame(1.03, $this->laneFit($this->player(1, 'L'), $left));
    }

    public function testRightFootNoBonusOnLeftLane(): void
    {
        $left = $this->zone(5, 2);
        $this->assertSame(0.98, $this->laneFit($this->player(1, 'R'), $left));
    }

    public function testCenterLaneNeverGivesBonus(): void
    {
        $center = $this->zone(5, 4); // col 4 → lane C
        $this->assertSame('C', PitchZoneHelper::laneCode(PitchZoneHelper::normalizeDisplayZone($center)));
        $this->assertSame(1.0, $this->laneFit($this->player(1, 'L'), $center));
        $this->assertSame(1.0, $this->laneFit($this->player(1, 'R'), $center));
    }

    public function testAllDisplayCellsUseTheirVisualLane(): void
    {
        $leftFooted = $this->player(1, 'L');
        $rightFooted = $this->player(2, 'R');

        for ($row = 1; $row <= 9; $row++) {
            for ($col = 1; $col <= 7; $col++) {
                $displayZone = $this->zone($row, $col);
                $expectedLane = $col <= 2 ? 'L' : ($col <= 5 ? 'C' : 'R');
                $actualLane = PitchZoneHelper::laneCode(
                    PitchZoneHelper::normalizeDisplayZone($displayZone)
                );

                $this->assertSame($expectedLane, $actualLane, "display cell $displayZone");

                $leftScore = $this->laneFit($leftFooted, $displayZone);
                $rightScore = $this->laneFit($rightFooted, $displayZone);
                if ($expectedLane === 'L') {
                    $this->assertSame(1.03, $leftScore, "left fit at display cell $displayZone");
                    $this->assertSame(0.98, $rightScore, "right fit at display cell $displayZone");
                } elseif ($expectedLane === 'R') {
                    $this->assertSame(0.98, $leftScore, "left fit at display cell $displayZone");
                    $this->assertSame(1.03, $rightScore, "right fit at display cell $displayZone");
                } else {
                    $this->assertSame(1.0, $leftScore, "left fit at display cell $displayZone");
                    $this->assertSame(1.0, $rightScore, "right fit at display cell $displayZone");
                }
            }
        }
    }

    public function testGoalkeeperDisplayCellHasNoLaneBonus(): void
    {
        $this->assertSame(
            'C',
            PitchZoneHelper::laneCode(PitchZoneHelper::normalizeDisplayZone(PitchZoneHelper::DISPLAY_GK_ZONE))
        );
        $this->assertSame(
            1.0,
            $this->laneFit($this->player(1, 'L'), PitchZoneHelper::DISPLAY_GK_ZONE)
        );
    }

    public function testTwoFootedGetsPartialBonusOnWideLane(): void
    {
        $right = $this->zone(5, 6); // lane R
        $full = $this->laneFit($this->player(1, 'R'), $right);
        $two  = $this->laneFit($this->player(1, 'LR'), $right);
        $this->assertGreaterThan(1.0, $two);
        $this->assertLessThan($full, $two);
    }

    // ── optimal assignment ──

    public function testOptimalPlacesLateralPlayerOnHisSide(): void
    {
        $left = $this->zone(5, 2);
        $center = $this->zone(5, 4);
        $zones = [$left, $center];
        $sala = $this->player(1, 'L');
        $fiore = $this->player(2, 'R');
        // Fiore has a marginally higher base; only the lane bonus should move Sala left.
        $matrix = [
            1 => [$left => 46.8 + 4.0, $center => 46.8],  // Sala: +bonus on left
            2 => [$left => 47.4,       $center => 47.4],  // Fiore: no lateral pref
        ];
        $result = $this->assign->invoke($this->helper, $zones, [$sala, $fiore], $matrix);

        $byZone = [];
        foreach ($result as $r) {
            $byZone[$r['zone']] = $r['player_id'];
        }
        $this->assertSame(1, $byZone[$left], 'left-footed Sala should take the left zone');
        $this->assertSame(2, $byZone[$center], 'Fiore should take the center zone');
    }

    public function testAssignmentMaximisesTotal(): void
    {
        $left = $this->zone(5, 2);
        $center = $this->zone(5, 4);
        $zones = [$left, $center];
        $a = $this->player(1, 'L');
        $b = $this->player(2, 'R');
        $matrix = [
            1 => [$left => 50.0, $center => 46.0],
            2 => [$left => 47.0, $center => 47.0],
        ];
        $result = $this->assign->invoke($this->helper, $zones, [$a, $b], $matrix);
        $total = 0.0;
        foreach ($result as $r) {
            $total += $matrix[$r['player_id']][$r['zone']];
        }
        // best = 50 (a-left) + 47 (b-center) = 97; the swap would be 47+46 = 93.
        $this->assertEqualsWithDelta(97.0, $total, 0.001);
    }

    public function testAssignsAtMostOnePlayerPerZoneAndDistinct(): void
    {
        $z1 = $this->zone(8, 2);
        $z2 = $this->zone(8, 3);
        $zones = [$z1, $z2];
        $players = [$this->player(1, 'L'), $this->player(2, 'R'), $this->player(3, 'R')];
        $matrix = [
            1 => [$z1 => 60.0, $z2 => 60.0],
            2 => [$z1 => 55.0, $z2 => 55.0],
            3 => [$z1 => 50.0, $z2 => 50.0],
        ];
        $result = $this->assign->invoke($this->helper, $zones, $players, $matrix);
        $this->assertCount(2, $result);
        $pids = array_column($result, 'player_id');
        $this->assertSame(count($pids), count(array_unique($pids)));
        // strongest two players win the two zones
        $this->assertEqualsWithDelta(1.0, in_array(1, $pids, true) ? 1.0 : 0.0, 0.0);
        $this->assertNotContains(3, $pids);
    }

    public function testOptimalAssignmentConsidersEveryCandidate(): void
    {
        $left = $this->zone(5, 2);
        $right = $this->zone(5, 6);
        $players = [];
        $matrix = [];
        for ($id = 1; $id <= 6; $id++) {
            $players[] = $this->player($id, 'L');
            $matrix[$id] = [$left => 101.0 - $id, $right => 0.0];
        }
        $players[] = $this->player(7, 'R');
        $matrix[7] = [$left => 94.0, $right => 94.0];

        $result = $this->assign->invoke($this->helper, [$left, $right], $players, $matrix);
        $byZone = [];
        foreach ($result as $row) {
            $byZone[$row['zone']] = $row['player_id'];
        }

        $this->assertSame(1, $byZone[$left]);
        $this->assertSame(7, $byZone[$right]);
    }
}
