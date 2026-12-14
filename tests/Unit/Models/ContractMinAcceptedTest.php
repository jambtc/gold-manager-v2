<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Contract;
use app\models\Player;

/**
 * Unit tests for Contract::calcMinAccepted().
 *
 * Covers:
 *  - Base floor (morale >= 50): 80% of market
 *  - Unhappy morale (25-49): 85% of market
 *  - Very unhappy morale (< 25): 90% of market
 *  - Chronic unhappiness (morale_low_weeks >= 3): +5% on top of morale tier
 *  - Active wage demand overrides morale floor when higher
 *  - Active wage demand lower than morale floor is ignored
 *  - Expired wage demand (null) is ignored
 *  - Reason codes are correct in every case
 */
final class ContractMinAcceptedTest extends \Codeception\Test\Unit
{
    private function makePlayer(int $morale, int $moraleWeeks = 0): Player
    {
        $p = new Player();
        $p->morale = $morale;
        $p->morale_low_weeks = $moraleWeeks;
        return $p;
    }

    // ── Base floor ────────────────────────────────────────────────────────────

    public function testBaseFlorIsEightyPercentWhenMoraleIsHigh(): void
    {
        $player = $this->makePlayer(70);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.80));
        verify($reason)->equals('base');
    }

    public function testBaseFlorAtExactlyFiftyMorale(): void
    {
        $player = $this->makePlayer(50);
        [$min, $reason] = Contract::calcMinAccepted($player, 20000, null);

        verify($min)->equals((int) floor(20000 * 0.80));
        verify($reason)->equals('base');
    }

    // ── Unhappy morale ────────────────────────────────────────────────────────

    public function testUnhappyMoraleRaisesFloorToEightyFive(): void
    {
        $player = $this->makePlayer(49);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.85));
        verify($reason)->equals('morale_unhappy');
    }

    public function testUnhappyMoraleAtExactlyTwentyFive(): void
    {
        $player = $this->makePlayer(25);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.85));
        verify($reason)->equals('morale_unhappy');
    }

    // ── Very unhappy morale ───────────────────────────────────────────────────

    public function testVeryUnhappyMoraleRaisesFloorToNinety(): void
    {
        $player = $this->makePlayer(24);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.90));
        verify($reason)->equals('morale_very_unhappy');
    }

    public function testVeryUnhappyMoraleAtZero(): void
    {
        $player = $this->makePlayer(0);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.90));
        verify($reason)->equals('morale_very_unhappy');
    }

    // ── Chronic unhappiness (morale_low_weeks >= 3) ──────────────────────────

    public function testChronicUnhappinessAddsFivePercentOnBase(): void
    {
        $player = $this->makePlayer(70, 3); // morale OK but long lasting
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.85)); // 80% + 5%
        verify($reason)->equals('morale_chronic');
    }

    public function testChronicUnhappinessAddsFivePercentOnUnhappy(): void
    {
        $player = $this->makePlayer(40, 4); // unhappy + chronic
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.90)); // 85% + 5%
        verify($reason)->equals('morale_chronic');
    }

    public function testChronicUnhappinessOnVeryUnhappyCapsTen(): void
    {
        $player = $this->makePlayer(10, 5); // very unhappy + chronic
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.95)); // 90% + 5% = 95%
        verify($reason)->equals('morale_chronic');
    }

    public function testTwoLowWeeksDoesNotTriggerChronic(): void
    {
        $player = $this->makePlayer(70, 2);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.80)); // no chronic bonus
        verify($reason)->equals('base');
    }

    // ── Wage demand ───────────────────────────────────────────────────────────

    public function testWageDemandBecomesFloorWhenHigherThanMoraleTier(): void
    {
        $player = $this->makePlayer(70); // base floor = 80% of 30000 = 24000
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, 28000); // demand > morale floor

        verify($min)->equals(28000);
        verify($reason)->equals('wage_demand');
    }

    public function testWageDemandIsIgnoredWhenLowerThanMoraleFloor(): void
    {
        $player = $this->makePlayer(10); // very unhappy: 90% of 30000 = 27000
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, 20000); // demand < morale floor

        verify($min)->equals((int) floor(30000 * 0.90));
        verify($reason)->equals('morale_very_unhappy');
    }

    public function testNullWageDemandIsIgnored(): void
    {
        $player = $this->makePlayer(70);
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, null);

        verify($min)->equals((int) floor(30000 * 0.80));
        verify($reason)->equals('base');
    }

    public function testWageDemandExactlyEqualToMoraleFloorUsesBase(): void
    {
        $player = $this->makePlayer(70); // floor = 24000
        [$min, $reason] = Contract::calcMinAccepted($player, 30000, 24000); // equal, not strictly greater

        // wage_demand is only applied when strictly greater than morale floor
        verify($min)->equals((int) floor(30000 * 0.80));
        verify($reason)->equals('base');
    }

    // ── Return type ───────────────────────────────────────────────────────────

    public function testReturnIsArrayWithTwoElements(): void
    {
        $player = $this->makePlayer(70);
        $result = Contract::calcMinAccepted($player, 20000, null);

        verify($result)->isArray();
        verify(count($result))->equals(2);
        verify($result[0])->isInt();
        verify($result[1])->isString();
    }
}
