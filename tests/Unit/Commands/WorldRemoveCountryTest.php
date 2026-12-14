<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

/**
 * Removing a CPU world is destructive (1000+ players, 700+ fixtures). These guard the two
 * refusals that must never be edited away — IT (the reference world with human managers) and
 * any country that has a human manager — and the player-first delete order that keeps the
 * SET-NULL players from being orphaned among the real free agents.
 */
final class WorldRemoveCountryTest extends \Codeception\Test\Unit
{
    private function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/commands/WorldController.php');
    }

    public function testItIsNeverRemoved(): void
    {
        $this->assertMatchesRegularExpression("/\\\$cc === 'IT'/", $this->source(), 'IT must be refused outright');
    }

    public function testAWorldWithHumanManagersIsRefused(): void
    {
        $src = $this->source();
        $this->assertStringContainsString("['not', ['user_id' => null]]", $src, 'must count human-managed teams');
        $this->assertStringContainsString('RIFIUTO', $src, 'and refuse when any exist');
    }

    public function testPreviewIsTheDefault(): void
    {
        $this->assertStringContainsString('public bool $dryRun = true;', $this->source());
    }

    public function testPlayersAreDeletedBeforeTeams(): void
    {
        $src = $this->source();
        $playerDel = strpos($src, "Player::deleteAll");
        $teamDel   = strpos($src, "Team::deleteAll");
        $this->assertNotFalse($playerDel);
        $this->assertNotFalse($teamDel);
        $this->assertLessThan($teamDel, $playerDel, 'players must be deleted before their teams');
    }
}
