<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AdminActivityFeedService;
use app\models\NewsItem;
use app\models\TeamTransaction;
use Codeception\Test\Unit;

final class AdminActivityFeedServiceTest extends Unit
{
    public function testTransactionCategoriesUseOperationalDomains(): void
    {
        $this->assertSame('market', AdminActivityFeedService::transactionCategory(TeamTransaction::CAT_MARKET_PLAYER));
        $this->assertSame('staff', AdminActivityFeedService::transactionCategory(TeamTransaction::CAT_MARKET_STAFF));
        $this->assertSame('infrastructure', AdminActivityFeedService::transactionCategory(TeamTransaction::CAT_STADIUM_UPGRADE));
        $this->assertSame('economy', AdminActivityFeedService::transactionCategory(TeamTransaction::CAT_MATCH_REVENUE));
    }

    public function testCompetitionTypeSeparatesAllMatchScopes(): void
    {
        $this->assertSame('league', AdminActivityFeedService::matchCategory('league'));
        $this->assertSame('friendly', AdminActivityFeedService::matchCategory('friendly'));
        $this->assertSame('friendly', AdminActivityFeedService::matchCategory('admin_test'));
        $this->assertSame('youth', AdminActivityFeedService::matchCategory('youth'));
    }

    public function testOnlyOperationalMatchEventsEnterFeed(): void
    {
        $this->assertTrue(AdminActivityFeedService::isSignificantMatchEvent('goal'));
        $this->assertTrue(AdminActivityFeedService::isSignificantMatchEvent('injury'));
        $this->assertTrue(AdminActivityFeedService::isSignificantMatchEvent('tactic_change'));
        $this->assertFalse(AdminActivityFeedService::isSignificantMatchEvent('midfield_duel'));
        $this->assertFalse(AdminActivityFeedService::isSignificantMatchEvent('attack_attempt'));
    }

    public function testOrchestratorFailuresAreErrors(): void
    {
        $this->assertSame('success', AdminActivityFeedService::orchestratorSeverity('ok'));
        $this->assertSame('info', AdminActivityFeedService::orchestratorSeverity('running'));
        $this->assertSame('error', AdminActivityFeedService::orchestratorSeverity('failed'));
    }

    public function testPrivateMessagesAreNeverExposed(): void
    {
        $this->assertFalse(AdminActivityFeedService::canExposeNews(NewsItem::CAT_MESSAGE));
        $this->assertTrue(AdminActivityFeedService::canExposeNews(NewsItem::CAT_SYSTEM));
    }
}
