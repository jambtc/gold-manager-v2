<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

final class AdminTestIsolationTest extends \Codeception\Test\Unit
{
    public function testPhpEngineStopsBeforePersistentSideEffects(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/components/MatchEngine.php');

        $this->assertMatchesRegularExpression(
            '/savePlayerStats\(\$fixture, \$state\);.*?competition\?->type === \'admin_test\'.*?return;.*?Competitive-only suspension serving/s',
            $source
        );
    }

    public function testAdminFriendlyExplainsSandboxSemantics(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/views/admin/friendly.php');

        $this->assertStringContainsString("Yii::t('app', 'Pure engine/AI commentary test')", $source);
        $this->assertStringContainsString("Yii::t('app', 'no effect on standings, fatigue, experience or team news.')", $source);
        $this->assertStringNotContainsString('Friendlies affect freshness and field experience', $source);
    }

    public function testCompetitionCardsLinkToTheirStanding(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/views/admin/competitions.php');

        $this->assertStringContainsString("['/standing/index', 'competitionId' => \$c['id']]", $source);
    }

    public function testPreMatchOrchestratorExcludesAdminTests(): void
    {
        $economy = (string) file_get_contents(dirname(__DIR__, 3) . '/commands/EconomyController.php');
        $admin = (string) file_get_contents(dirname(__DIR__, 3) . '/controllers/AdminController.php');

        $this->assertStringContainsString("->andWhere(['<>', 'c.type', 'admin_test'])", $economy);
        $this->assertStringContainsString('$fixture->pre_match_notified = 1;', $admin);
    }
}
