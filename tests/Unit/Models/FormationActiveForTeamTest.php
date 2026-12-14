<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Formation;

/**
 * SIP-0217 §11: "the team's active formation" was queried ~14 times in three shapes — bare
 * is_active, is_active + is_youth=0, and a defensive is_youth 0-or-NULL — plus one raw SQL in
 * FixtureController. Verified on real data (VPS + local): youth formations are never active and
 * is_youth is never NULL, so the shapes agreed by luck. Consolidated into Formation::activeForTeam.
 * These guard the single definition and make sure the raw-SQL variant does not creep back.
 */
final class FormationActiveForTeamTest extends \Codeception\Test\Unit
{
    public function testTheCanonicalMethodExists(): void
    {
        $this->assertTrue(method_exists(Formation::class, 'activeForTeam'));
    }

    public function testTheRawSqlActiveFormationQueryIsGone(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/FixtureController.php');
        $this->assertStringNotContainsString(
            'SELECT id FROM {{%formation}} WHERE team_id',
            $src,
            'the raw-SQL active-formation lookup must be replaced by activeForTeam'
        );
    }

    public function testCallersUseTheCanonicalMethod(): void
    {
        $files = [
            'controllers/FormationController.php',
            'controllers/MarkingController.php',
            'controllers/FixtureController.php',
            'components/FormationStrengthHelper.php',
            'components/CpuFormationService.php',
            'components/FixtureViewHelper.php',
            'components/DailyActionsBuilder.php',
            'components/YouthLeagueService.php',
            'controllers/LiveActionController.php',
        ];
        foreach ($files as $rel) {
            $src = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
            $this->assertStringContainsString('activeForTeam(', $src, "{$rel} must use Formation::activeForTeam");
        }
    }
}
