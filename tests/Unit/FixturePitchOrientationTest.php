<?php

declare(strict_types=1);

namespace app\tests\Unit;

final class FixturePitchOrientationTest extends \Codeception\Test\Unit
{
    public function testCombinedAwayPitchMirrorsRowsAndColumns(): void
    {
        // Structured display zones are point-mirrored only by the 3D adapter.
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/web/bundles/fixture/pitch-3d.js'
        );

        $this->assertStringContainsString('(9 - row) * 7 + (8 - col)', $source);
    }

    public function testLegacyTwoDimensionalPartialIsRemoved(): void
    {
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/views/fixture/_pitch_grid_static.php');
    }

    public function testLiveReloadsSnapshotFormationAtKickoff(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/web/bundles/fixture/live.js'
        );

        $kickoffBlockStart = strpos($source, "if (ev.type === 'kickoff')");
        $this->assertNotFalse($kickoffBlockStart);

        $kickoffBlock = substr($source, (int) $kickoffBlockStart, 500);
        $this->assertStringContainsString('window._refreshFormationsOnSub()', $kickoffBlock);
    }
}
