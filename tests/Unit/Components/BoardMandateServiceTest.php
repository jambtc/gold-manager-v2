<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\BoardMandate;

/**
 * SIP-0150 — Board Mandate evaluation logic.
 *
 * Tests mandate achievement rules without touching the DB.
 */
final class BoardMandateServiceTest extends \Codeception\Test\Unit
{
    // ── isAchieved ────────────────────────────────────────────────────────────

    public function testChampionRequiresFirstPlace(): void
    {
        $m = $this->createMandate(BoardMandate::OBJ_CHAMPION);
        $this->assertTrue($m->isAchieved(1, 16));
        $this->assertFalse($m->isAchieved(2, 16));
    }

    public function testTop3AchievedUpToPosition3(): void
    {
        $m = $this->createMandate(BoardMandate::OBJ_TOP3);
        $this->assertTrue($m->isAchieved(1, 16));
        $this->assertTrue($m->isAchieved(3, 16));
        $this->assertFalse($m->isAchieved(4, 16));
    }

    public function testTop5AchievedUpToPosition5(): void
    {
        $m = $this->createMandate(BoardMandate::OBJ_TOP5);
        $this->assertTrue($m->isAchieved(5, 16));
        $this->assertFalse($m->isAchieved(6, 16));
    }

    public function testAvoidRelegationPassesIfNotInLastThree(): void
    {
        // 16 teams → relegation zone = 14, 15, 16 → safe if pos <= 13
        $m = $this->createMandate(BoardMandate::OBJ_AVOID_RELEGATION);
        $this->assertTrue($m->isAchieved(13, 16));
        $this->assertFalse($m->isAchieved(14, 16));
        $this->assertFalse($m->isAchieved(16, 16));
    }

    public function testAvoidRelegationWithSmallerLeague(): void
    {
        // 10 teams → last 3 = 8,9,10 → safe if pos <= 7
        $m = $this->createMandate(BoardMandate::OBJ_AVOID_RELEGATION);
        $this->assertTrue($m->isAchieved(7, 10));
        $this->assertFalse($m->isAchieved(8, 10));
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function createMandate(string $objective): BoardMandate
    {
        $m = new BoardMandate();
        $m->objective = $objective;
        return $m;
    }
}
