<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

/**
 * A new league may be added only between seasons, never mid-championship — otherwise it would
 * start at round 1 while the world is at round 10, permanently behind. This guards that the
 * seed action is actually gated (a future edit cannot quietly drop the check) and that the
 * gate reasons on real season state, not a flag.
 */
final class SeedCountryGateTest extends \Codeception\Test\Unit
{
    public function testSeedActionIsGated(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/AdminController.php');

        $this->assertStringContainsString('canSeedNewLeague()', $src, 'seeding must consult the gate');
        // The gate must sit BEFORE the actual WorldSeeder call.
        $gatePos = strpos($src, 'canSeedNewLeague()');
        $seedPos = strpos($src, '(new WorldSeeder())->run');
        $this->assertNotFalse($gatePos);
        $this->assertNotFalse($seedPos);
        $this->assertLessThan($seedPos, $gatePos, 'the gate must be checked before seeding');
    }

    public function testGateDefinesMidSeasonAsPlayedAndUnplayedTogether(): void
    {
        // A season is "in progress" only when a league has BOTH finished and scheduled
        // fixtures — so an unstarted or a fully finished league does not block a new one.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/AdminController.php');
        $this->assertMatchesRegularExpression('/SUM\(f\.status = :done\) > 0 AND SUM\(f\.status = :todo\) > 0/', $src);
    }
}
