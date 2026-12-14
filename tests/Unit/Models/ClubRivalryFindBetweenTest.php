<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\ClubRivalry;

/**
 * SIP-0217 §9: the "rivalry between two teams" lookup was copied four times — twice as an
 * OR-both-ways query (FixtureController) and twice as a min/max + findOne (NarrativeNews,
 * Reputation). Consolidated into ClubRivalry::findBetween, which relies on the rows being
 * stored normalized (team_a_id < team_b_id) by the only writer. These guard the single method
 * and make sure no caller quietly reintroduces its own copy.
 */
final class ClubRivalryFindBetweenTest extends \Codeception\Test\Unit
{
    public function testTheCanonicalMethodExists(): void
    {
        $this->assertTrue(method_exists(ClubRivalry::class, 'findBetween'));
    }

    public function testFixtureControllerUsesTheMethodNotItsOwnQuery(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/FixtureController.php');
        $this->assertStringContainsString('ClubRivalry::findBetween(', $src);
        // The old OR-both-ways rivalry query must be gone.
        $this->assertStringNotContainsString("'team_b_id' => \$awayId", $src);
    }

    public function testServicesUseTheMethodNotTheirOwnMinMaxLookup(): void
    {
        foreach (['NarrativeNewsService', 'ReputationService'] as $service) {
            $src = (string) file_get_contents(dirname(__DIR__, 3) . "/components/{$service}.php");
            $this->assertStringContainsString('findBetween(', $src, "{$service} must use findBetween");
            $this->assertStringNotContainsString(
                "ClubRivalry::findOne(['team_a_id'",
                $src,
                "{$service} must not keep its own pair lookup"
            );
        }
    }
}
