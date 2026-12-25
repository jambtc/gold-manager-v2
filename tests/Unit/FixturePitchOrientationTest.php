<?php

declare(strict_types=1);

namespace app\tests\Unit;

final class FixturePitchOrientationTest extends \Codeception\Test\Unit
{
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
