<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PitchZoneHelper as PZ;

/**
 * SIP-0212 fix: stored-display zones (1001-1063) are DISPLAY cells and must map to
 * canonical zones via the legacy/display path — never be reinterpreted as an
 * already-canonical zone. Display cells 10/21/22/… collide numerically with
 * canonical zones (display 10 == canonical GK zone 10), which used to drop e.g. a
 * striker into the GK slot and tank the GK department score.
 */
final class PitchZoneStoredDisplayTest extends \Codeception\Test\Unit
{
    public function testStoredDisplayCollisionIsNotTreatedAsGoalkeeper(): void
    {
        // 1010 = stored display cell 10 (an attacking cell), NOT the GK zone.
        $canonical = PZ::normalizeToCurrent(1010);
        $this->assertNotSame(PZ::GK_ZONE, $canonical);
        $this->assertFalse(PZ::coords(1010)['is_gk']);
    }

    public function testRealGoalkeeperStorageStillMapsToGk(): void
    {
        // The GK is stored as the raw display GK zone (64), not a stored-display value.
        $this->assertSame(PZ::GK_ZONE, PZ::normalizeToCurrent(64));
        // Raw canonical GK is unchanged.
        $this->assertSame(PZ::GK_ZONE, PZ::normalizeToCurrent(PZ::GK_ZONE));
    }

    public function testAllCollisionCellsResolveToOutfield(): void
    {
        // Every stored-display cell whose decoded value collides with a canonical
        // zone must still resolve to a non-GK outfield zone.
        foreach ([10, 21, 22, 23, 31, 32, 33, 41, 42, 43, 51, 52, 53, 61, 62, 63] as $display) {
            $stored = PZ::encodeStoredDisplayZone($display);
            $this->assertFalse(PZ::coords($stored)['is_gk'], "stored {$stored} must not be GK");
            $this->assertNotSame(PZ::GK_ZONE, PZ::normalizeToCurrent($stored), "stored {$stored} must not be GK zone");
        }
    }

    public function testOutfieldCanonicalRoundTrip(): void
    {
        // canonical → display → stored → normalize must return the original zone.
        $fail = 0;
        foreach (range(2, 10) as $row) {
            foreach ([1, 2, 3] as $lane) {
                $canon = PZ::zone($row, $lane);
                if (!PZ::isCurrentZone($canon)) {
                    continue;
                }
                $stored = PZ::encodeStoredDisplayZone(PZ::toLegacyDisplayZone($canon));
                if (PZ::normalizeToCurrent($stored) !== $canon) {
                    $fail++;
                }
            }
        }
        $this->assertSame(0, $fail);
    }

    public function testNonCollidingStoredZoneUnchanged(): void
    {
        // 1045 decodes to display 45 (lane 5 → invalid canonical), which already used
        // the legacy path before the fix: behaviour must be identical (and non-GK).
        $this->assertFalse(PZ::coords(1045)['is_gk']);
        $this->assertTrue(PZ::isCurrentZone(PZ::normalizeToCurrent(1045)));
    }

    /**
     * onPitchSql is the single SQL rule for "is this slot on the pitch", the PHP twin of the
     * Go engine's OnPitchSQL. Two raw copies of it (FixtureLiveDataService, FixtureController)
     * had dropped the GK DISPLAY zone (64), so a keeper stored there was left out of the
     * count — the same drift that made the Go safety net rebuild valid CPU formations. These
     * pin the four zone families the rule must accept, so a copy can never quietly diverge.
     */
    public function testOnPitchSqlAcceptsEveryOnPitchZoneFamily(): void
    {
        $clause = PZ::onPitchSql('fs.zone');

        $this->assertStringContainsString('fs.zone = 10', $clause, 'canonical GK');
        $this->assertStringContainsString('fs.zone = 64', $clause, 'display GK — the dropped one');
        $this->assertStringContainsString('fs.zone BETWEEN 20 AND 103', $clause, 'canonical outfield');
        $this->assertStringContainsString('fs.zone BETWEEN 1001 AND 1063', $clause, 'stored-display');
        $this->assertMatchesRegularExpression('/MOD\(fs\.zone,\s*10\)/', $clause, 'lane guard');
    }

    public function testOnPitchSqlAppliesTheGivenColumn(): void
    {
        $clause = PZ::onPitchSql('foo.zone');
        $this->assertStringContainsString('foo.zone = 64', $clause);
        $this->assertStringNotContainsString('(zone ', $clause, 'must not leak a bare column');
    }
}
