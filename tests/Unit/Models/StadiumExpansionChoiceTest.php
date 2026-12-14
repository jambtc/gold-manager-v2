<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0293 point 2: the manager can pick +5,000 (standard price) or +10,000
 * seats (random 0-30% discount off double price, rolled once and locked)
 * for the next stadium upgrade step.
 */
final class StadiumExpansionChoiceTest extends Unit
{
    private ?Transaction $_transaction = null;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function team(int $budget = 1000000): Team
    {
        $team = new Team(['name' => 'ExpansionChoice-' . bin2hex(random_bytes(4)), 'is_cpu' => 1, 'budget' => $budget]);
        $this->assertTrue($team->save(false));
        return $team;
    }

    private function stadium(int $teamId, int $upgradeCost = 500000): Stadium
    {
        $stadium = new Stadium(['team_id' => $teamId, 'name' => 'Expansion test stadium', 'capacity' => 10000,
            'level' => 1, 'upgrade_cost' => $upgradeCost, 'ticket_price' => 20, 'friendly_ticket_price' => 10]);
        $this->assertTrue($stadium->save(false));
        return $stadium;
    }

    public function testDefaultsToStandardFiveThousandWhenNoChoiceMade(): void
    {
        $team = $this->team();
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertSame(Stadium::CAPACITY_PER_LEVEL, $stadium->pendingCapacityDelta());
        $this->assertSame(500000, $stadium->pendingUpgradeCost());
    }

    public function testChooseExpansionSizeLargeLocksADiscountBelowDoublePrice(): void
    {
        $team = $this->team();
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
        $stadium->refresh();

        $this->assertSame(Stadium::EXPANSION_SIZE_LARGE, $stadium->pending_expansion_size);
        $this->assertSame(Stadium::EXPANSION_SIZE_LARGE, $stadium->pendingCapacityDelta());
        // Discounted 0-30% off double price (1,000,000): between 700,000 and 1,000,000.
        $this->assertGreaterThanOrEqual(700000, $stadium->pending_expansion_cost);
        $this->assertLessThanOrEqual(1000000, $stadium->pending_expansion_cost);
        $this->assertSame($stadium->pending_expansion_cost, $stadium->pendingUpgradeCost());
    }

    public function testChooseExpansionSizeLargeDoesNotReRollOnceLocked(): void
    {
        $team = $this->team();
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
        $firstCost = $stadium->pending_expansion_cost;

        // Re-selecting 10,000 again must NOT re-roll the discount.
        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
        $stadium->refresh();

        $this->assertSame($firstCost, $stadium->pending_expansion_cost);
    }

    public function testChooseExpansionSizeStandardClearsPendingLargeChoice(): void
    {
        $team = $this->team();
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_STANDARD));
        $stadium->refresh();

        $this->assertNull($stadium->pending_expansion_size);
        $this->assertNull($stadium->pending_expansion_cost);
        $this->assertSame(Stadium::CAPACITY_PER_LEVEL, $stadium->pendingCapacityDelta());
        $this->assertSame(500000, $stadium->pendingUpgradeCost());
    }

    public function testStartConstructionDefaultsToStandardFiveThousandAndChargesUpgradeCost(): void
    {
        $team = $this->team(1000000);
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertTrue($stadium->startConstruction());

        $team->refresh();
        $this->assertSame(500000, 1000000 - (int) $team->budget);
        $this->assertSame(Stadium::CAPACITY_PER_LEVEL, (int) $stadium->construction_capacity_delta);
    }

    public function testStartConstructionUsesLockedLargeChoiceExactlyOnce(): void
    {
        $team = $this->team(1000000);
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertTrue($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
        $lockedCost = $stadium->pending_expansion_cost;
        $this->assertLessThan(1000000, $lockedCost); // sanity: a discount really was applied

        $this->assertTrue($stadium->startConstruction());

        $team->refresh();
        $this->assertSame($lockedCost, 1000000 - (int) $team->budget);
        $this->assertSame(Stadium::EXPANSION_SIZE_LARGE, (int) $stadium->construction_capacity_delta);
        // The choice is consumed once construction starts.
        $this->assertNull($stadium->pending_expansion_size);
        $this->assertNull($stadium->pending_expansion_cost);

        $logged = TeamTransaction::find()
            ->where(['team_id' => $team->id, 'category' => TeamTransaction::CAT_STADIUM_UPGRADE])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        $this->assertNotNull($logged);
        $this->assertSame(-$lockedCost, (int) $logged->amount);
    }

    public function testChooseExpansionSizeRejectsInvalidSize(): void
    {
        $team = $this->team();
        $stadium = $this->stadium((int) $team->id, 500000);

        $this->assertFalse($stadium->chooseExpansionSize(7500));
    }

    public function testChooseExpansionSizeRejectedWhileUnderConstruction(): void
    {
        $team = $this->team(1000000);
        $stadium = $this->stadium((int) $team->id, 500000);
        $this->assertTrue($stadium->startConstruction());

        $this->assertFalse($stadium->chooseExpansionSize(Stadium::EXPANSION_SIZE_LARGE));
    }
}
