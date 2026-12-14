<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerAttributeHelper;
use app\models\Player;

/**
 * SIP-0217 §6: the "role → OVR → form/freshness/condition" sort (SIP-0210 #3) was copied
 * identically in three views/controllers. Consolidated into one helper. The third caller
 * sorts Contracts, not Players, so the extractor must unwrap the Player from any element.
 */
final class PlayerSortByPositionOvrTest extends \Codeception\Test\Unit
{
    private function player(string $pos, int $ovr, int $form = 50, int $fresh = 50, int $cond = 50): Player
    {
        $p = new Player();
        $p->position = $pos;
        // getNaturalOverall derives from skills; set them so the natural overall ranks as intended.
        $p->skill_po = $ovr; $p->skill_df = $ovr; $p->skill_cn = $ovr; $p->skill_pa = $ovr;
        $p->skill_rg = $ovr; $p->skill_cr = $ovr; $p->skill_tc = $ovr; $p->skill_tr = $ovr; $p->skill_cp = $ovr;
        $p->form = $form; $p->freshness = $fresh; $p->condition = $cond;
        return $p;
    }

    public function testRoleOrderComesFirst(): void
    {
        $fw = $this->player('FW', 99);
        $gk = $this->player('GK', 10);
        $df = $this->player('DF', 50);
        $sorted = PlayerAttributeHelper::sortByPositionAndOvr([$fw, $df, $gk]);

        // GK first despite the lowest OVR: role dominates.
        $this->assertSame('GK', $sorted[0]->position);
        $this->assertSame('DF', $sorted[1]->position);
        $this->assertSame('FW', $sorted[2]->position);
    }

    public function testWithinSameRoleHigherOvrFirst(): void
    {
        $weak = $this->player('MF', 40);
        $strong = $this->player('MF', 90);
        $sorted = PlayerAttributeHelper::sortByPositionAndOvr([$weak, $strong]);

        $this->assertGreaterThan($sorted[1]->getNaturalOverall(), $sorted[0]->getNaturalOverall());
    }

    public function testTieBreakByFormThenFreshnessThenCondition(): void
    {
        $a = $this->player('DF', 60, 40, 50, 50);
        $b = $this->player('DF', 60, 80, 50, 50); // same OVR, better form
        $sorted = PlayerAttributeHelper::sortByPositionAndOvr([$a, $b]);

        $this->assertSame(80, $sorted[0]->form, 'better form wins the tie');
    }

    public function testExtractorUnwrapsThePlayer(): void
    {
        // Simulates the contract case: elements are wrappers holding a ->player.
        $wrap = static function (Player $p): object {
            return (object) ['player' => $p];
        };
        $items = [$wrap($this->player('FW', 90)), $wrap($this->player('GK', 20))];

        $sorted = PlayerAttributeHelper::sortByPositionAndOvr($items, static fn($c) => $c->player);

        $this->assertSame('GK', $sorted[0]->player->position, 'GK first even when wrapped');
    }

    public function testUnknownPositionSortsLast(): void
    {
        $mystery = $this->player('XX', 99);
        $gk = $this->player('GK', 10);
        $sorted = PlayerAttributeHelper::sortByPositionAndOvr([$mystery, $gk]);

        $this->assertSame('GK', $sorted[0]->position);
        $this->assertSame('XX', $sorted[1]->position, 'unknown role goes to the back');
    }
}
