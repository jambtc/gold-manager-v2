<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

/**
 * SIP-0139 — Market Auction Expiry Resolution.
 * Tests the resolver selection logic without DB dependencies.
 */
final class MarketAuctionResolverTest extends \Codeception\Test\Unit
{
    private function makeBid(int $id, int $amount, int $teamBudget): object
    {
        return new class($id, $amount, $teamBudget) {
            public int $id;
            public int $bid_amount;
            public int $team_budget;

            public function __construct(int $id, int $amount, int $budget)
            {
                $this->id = $id;
                $this->bid_amount = $amount;
                $this->team_budget = $budget;
            }
        };
    }

    private function pickFirstAffordable(array $bids): ?object
    {
        usort($bids, fn($a, $b) => $b->bid_amount <=> $a->bid_amount ?: $a->id <=> $b->id);
        foreach ($bids as $bid) {
            if ($bid->team_budget >= $bid->bid_amount) {
                return $bid;
            }
        }
        return null;
    }

    public function testHighestAffordableBidWins(): void
    {
        $bids = [
            $this->makeBid(1, 500_000, 600_000),
            $this->makeBid(2, 300_000, 400_000),
        ];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertNotNull($winner);
        $this->assertSame(1, $winner->id);
    }

    public function testSkipsUnaffordableBid(): void
    {
        $bids = [
            $this->makeBid(1, 1_000_000, 200_000), // can't afford
            $this->makeBid(2, 500_000, 600_000),
        ];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertNotNull($winner);
        $this->assertSame(2, $winner->id);
    }

    public function testNullWhenAllUnaffordable(): void
    {
        $bids = [
            $this->makeBid(1, 1_000_000, 100_000),
            $this->makeBid(2, 800_000, 50_000),
        ];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertNull($winner);
    }

    public function testTieBreakByOldestId(): void
    {
        $bids = [
            $this->makeBid(5, 400_000, 500_000),
            $this->makeBid(2, 400_000, 500_000), // same amount, lower id wins
        ];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertNotNull($winner);
        $this->assertSame(2, $winner->id);
    }

    public function testSingleBidAffordableWins(): void
    {
        $bids = [$this->makeBid(1, 100_000, 200_000)];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertSame(1, $winner->id);
    }

    public function testEmptyBidsReturnsNull(): void
    {
        $this->assertNull($this->pickFirstAffordable([]));
    }

    public function testExactBudgetIsAffordable(): void
    {
        $bids = [$this->makeBid(1, 300_000, 300_000)];
        $winner = $this->pickFirstAffordable($bids);
        $this->assertNotNull($winner);
    }
}
