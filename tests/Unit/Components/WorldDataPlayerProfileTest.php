<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\WorldData;
use app\components\seeders\PlayerSeeder;

/**
 * SIP-0143 — Player seeding role profiles and foot calibration.
 */
final class WorldDataPlayerProfileTest extends \Codeception\Test\Unit
{
    private const ALL_STATS = ['skill_po','skill_df','skill_cn','skill_pa','skill_rg','skill_cr','skill_tc','skill_tr'];

    // ── statProfile ───────────────────────────────────────────────────────────

    public function testGkHasSkillPoAsPrimary(): void
    {
        $p = WorldData::statProfile('GK');
        $this->assertContains('skill_po', $p['primary']);
        $this->assertNotContains('skill_tr', $p['primary']);
    }

    public function testDfHasDefAndCnAsPrimary(): void
    {
        $p = WorldData::statProfile('DF');
        $this->assertContains('skill_df', $p['primary']);
        $this->assertContains('skill_cn', $p['primary']);
        $this->assertNotContains('skill_tr', $p['primary']);
    }

    public function testMfHasPaAndRgAsPrimary(): void
    {
        $p = WorldData::statProfile('MF');
        $this->assertContains('skill_pa', $p['primary']);
        $this->assertContains('skill_rg', $p['primary']);
    }

    public function testFwHasTrAndTcAsPrimary(): void
    {
        $p = WorldData::statProfile('FW');
        $this->assertContains('skill_tr', $p['primary']);
        $this->assertContains('skill_tc', $p['primary']);
        $this->assertNotContains('skill_df', $p['primary']);
    }

    public function testProfileCoversAll8Stats(): void
    {
        foreach (['GK', 'DF', 'MF', 'FW'] as $pos) {
            $p = WorldData::statProfile($pos);
            $covered = array_merge($p['primary'], $p['secondary'], $p['low']);
            sort($covered);
            $expected = self::ALL_STATS;
            sort($expected);
            $this->assertSame($expected, $covered, "Profile $pos missing stats");
        }
    }

    // ── randomFoot distribution ───────────────────────────────────────────────

    public function testRandomFootReturnsValidValues(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertContains(WorldData::randomFoot(), ['R', 'L', 'LR']);
        }
    }

    public function testRandomFootDistributionIsReasonable(): void
    {
        $counts = ['R' => 0, 'L' => 0, 'LR' => 0];
        $n = 1000;
        for ($i = 0; $i < $n; $i++) {
            $counts[WorldData::randomFoot()]++;
        }
        // R ≈ 45%, L ≈ 40%, LR ≈ 15% — allow ±10% absolute tolerance
        $this->assertGreaterThan(350, $counts['R'], 'R too rare');
        $this->assertLessThan(550, $counts['R'], 'R too common');
        $this->assertGreaterThan(300, $counts['L'], 'L too rare');
        $this->assertLessThan(500, $counts['L'], 'L too common');
        $this->assertGreaterThan(50, $counts['LR'], 'LR too rare');
        $this->assertLessThan(250, $counts['LR'], 'LR too common');
    }

    // ── PlayerSeeder general_skill excludes skill_cp ──────────────────────────

    public function testGeneralSkillExcludesSkillCp(): void
    {
        $seeder = new PlayerSeeder();
        $attrs  = $seeder->buildAttributes('FW', 9, 'Test Player', 'ITA');

        $manualAvg = (int) round(
            array_sum(array_map(fn($k) => $attrs[$k], self::ALL_STATS)) / 8
        );
        $this->assertSame($manualAvg, $attrs['general_skill'], 'general_skill includes skill_cp');
    }

    // ── Primary skills higher than low skills ─────────────────────────────────

    public function testPrimarySkillsHigherThanLowOnAverage(): void
    {
        $seeder = new PlayerSeeder();
        $totals = ['GK' => [], 'DF' => [], 'MF' => [], 'FW' => []];

        // Build 30 players per position for a statistical check
        foreach (array_keys($totals) as $pos) {
            $profile = WorldData::statProfile($pos);
            for ($i = 0; $i < 30; $i++) {
                $attrs = $seeder->buildAttributes($pos, $i + 1, "Player$i");
                $primaryAvg = array_sum(array_map(fn($s) => $attrs[$s], $profile['primary'])) / count($profile['primary']);
                $lowAvg     = array_sum(array_map(fn($s) => $attrs[$s], $profile['low'])) / count($profile['low']);
                $totals[$pos][] = $primaryAvg - $lowAvg;
            }
        }

        foreach ($totals as $pos => $diffs) {
            $avgDiff = array_sum($diffs) / count($diffs);
            $this->assertGreaterThan(10, $avgDiff, "$pos: primary skills not higher than low");
        }
    }
}
