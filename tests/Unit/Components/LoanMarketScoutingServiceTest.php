<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LoanMarketScoutingService;

/**
 * SIP-0172 #8 — Loan market scouting: candidate selection and tier-aware
 * accept/reject thresholds. Tests pure logic without touching the DB.
 */
final class LoanMarketScoutingServiceTest extends \Codeception\Test\Unit
{
    // ── minKeepForPosition ──────────────────────────────────────────────────

    public function testMinKeepForKnownPositions(): void
    {
        $this->assertSame(2, LoanMarketScoutingService::minKeepForPosition('GK'));
        $this->assertSame(5, LoanMarketScoutingService::minKeepForPosition('DF'));
        $this->assertSame(5, LoanMarketScoutingService::minKeepForPosition('MF'));
        $this->assertSame(1, LoanMarketScoutingService::minKeepForPosition('WG'));
        $this->assertSame(3, LoanMarketScoutingService::minKeepForPosition('FW'));
    }

    public function testMinKeepIsCaseInsensitive(): void
    {
        $this->assertSame(2, LoanMarketScoutingService::minKeepForPosition('gk'));
    }

    public function testMinKeepDefaultsToOneForUnknownPosition(): void
    {
        $this->assertSame(1, LoanMarketScoutingService::minKeepForPosition('XX'));
    }

    // ── selectLoanCandidate ─────────────────────────────────────────────────

    private function player(int $id, string $position, int $skill, int $age): array
    {
        return ['id' => $id, 'position' => $position, 'general_skill' => $skill, 'age' => $age];
    }

    public function testNoSurplusReturnsNull(): void
    {
        // GK min-keep is 2: a squad with exactly 2 GKs has no spare to loan out.
        $players = [
            $this->player(1, 'GK', 70, 25),
            $this->player(2, 'GK', 65, 22),
        ];
        $this->assertNull(LoanMarketScoutingService::selectLoanCandidate($players, []));
    }

    public function testSurplusPicksLowestSkillBackup(): void
    {
        // 3 DFs, min-keep is 5 -> wait, 3 <= 5 means no surplus for DF.
        // Use FW (min-keep 3) with 4 players -> one surplus.
        $players = [
            $this->player(1, 'FW', 80, 28),
            $this->player(2, 'FW', 60, 24),
            $this->player(3, 'FW', 75, 21),
            $this->player(4, 'FW', 60, 19), // same skill as #2, younger
        ];
        $picked = LoanMarketScoutingService::selectLoanCandidate($players, []);
        $this->assertNotNull($picked);
        // Lowest skill (60) ties between #2 and #4; #4 is younger -> chosen.
        $this->assertSame(4, $picked['id']);
    }

    public function testAlreadyListedPlayersAreExcluded(): void
    {
        $players = [
            $this->player(1, 'FW', 80, 28),
            $this->player(2, 'FW', 60, 24),
            $this->player(3, 'FW', 75, 21),
            $this->player(4, 'FW', 55, 19), // lowest skill, but already listed
        ];
        $picked = LoanMarketScoutingService::selectLoanCandidate($players, [4 => true]);
        $this->assertNotNull($picked);
        $this->assertSame(2, $picked['id']);
    }

    public function testAllSurplusAlreadyListedReturnsNull(): void
    {
        $players = [
            $this->player(1, 'FW', 80, 28),
            $this->player(2, 'FW', 60, 24),
            $this->player(3, 'FW', 75, 21),
            $this->player(4, 'FW', 55, 19),
        ];
        // Only #4 is the surplus slot; if it's listed, nothing remains.
        $picked = LoanMarketScoutingService::selectLoanCandidate(
            [$players[0], $players[1], $players[2], $players[3]],
            [1 => true, 2 => true, 3 => true, 4 => true]
        );
        $this->assertNull($picked);
    }

    // ── loanThresholds ──────────────────────────────────────────────────────

    public function testSameTierUsesBaseThresholds(): void
    {
        // Realistic ratio per generateCandidates(): asking is 5-30% of market, here 20%.
        $t = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 2, 2);
        $this->assertSame(110_000, $t['accept']); // 110% of the asking fee
        $this->assertSame(60_000, $t['reject']); // 60% of the asking fee
    }

    /**
     * Bug fix 2026-12-12: with the old formula (max(85% of asking, 80% of
     * market)), this same input produced an accept threshold of 400,000 —
     * 4x the asking fee and close to the player's full transfer value —
     * because asking is deliberately only a fraction of market for loans.
     * That made loan offers get rejected even at several times the asking
     * fee, exactly as a user reported in production. The threshold must
     * scale off the asking fee, not a market-value floor.
     */
    public function testAcceptThresholdScalesWithAskingNotMarketValue(): void
    {
        $t = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 2, 2);
        $this->assertLessThan(500_000, $t['accept']);
        $this->assertSame(110_000, $t['accept']);

        // Doubling a realistic asking fee must clear the accept threshold.
        $this->assertGreaterThanOrEqual($t['accept'], 200_000);
    }

    public function testHigherTierBorrowerFacesStricterThresholds(): void
    {
        // Lending club is Serie A (1), borrowing club is Serie C (3) -> gap = 2.
        $base = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 1, 1);
        $stricter = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 1, 3);

        $this->assertGreaterThan($base['accept'], $stricter['accept']);
        $this->assertGreaterThan($base['reject'], $stricter['reject']);
        $this->assertSame((int) round($base['accept'] * 1.30), $stricter['accept']);
        $this->assertSame((int) round($base['reject'] * 1.20), $stricter['reject']);
    }

    public function testLowerTierBorrowerDoesNotGetEasierThresholds(): void
    {
        // Lending club is Serie C (3), borrowing club is Serie A (1) -> no bonus.
        $base = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 3, 3);
        $favoured = LoanMarketScoutingService::loanThresholds(500_000, 100_000, 3, 1);

        $this->assertSame($base['accept'], $favoured['accept']);
        $this->assertSame($base['reject'], $favoured['reject']);
    }
}
