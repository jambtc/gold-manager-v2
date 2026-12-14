<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureViewHelper;
use app\models\Competition;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\MatchEvent;
use app\models\Team;

/**
 * The dashboard used to draw the viewer's own team on the left of every "VS" card, so an away
 * match was shown mirrored against reality. orderedSides fixes the order at the source: home
 * is home and away is away, whoever is looking — only the "mine" flags depend on the viewer.
 */
final class FixtureViewHelperTest extends \Codeception\Test\Unit
{
    private function fixture(): Fixture
    {
        $home = new Team();
        $home->id = 1;
        $home->name = 'Squadra Casa';
        $away = new Team();
        $away->id = 2;
        $away->name = 'Squadra Ospite';

        $fixture = new Fixture();
        $fixture->home_team_id = 1;
        $fixture->away_team_id = 2;
        $fixture->populateRelation('homeTeam', $home);
        $fixture->populateRelation('awayTeam', $away);

        return $fixture;
    }

    public function testHomeStaysLeftWhenTheViewerIsTheAwayTeam(): void
    {
        // The regression: viewer is the AWAY side, yet home must still be returned as home.
        $sides = FixtureViewHelper::orderedSides($this->fixture(), 2);

        $this->assertSame('Squadra Casa', $sides['home']->name, 'home side must be the real home team');
        $this->assertSame('Squadra Ospite', $sides['away']->name, 'away side must be the real away team');
        $this->assertFalse($sides['iAmHome']);
        $this->assertFalse($sides['homeIsMine']);
        $this->assertTrue($sides['awayIsMine']);
    }

    public function testViewerAsHomeTeamFlagsHomeSide(): void
    {
        $sides = FixtureViewHelper::orderedSides($this->fixture(), 1);

        $this->assertSame('Squadra Casa', $sides['home']->name);
        $this->assertTrue($sides['iAmHome']);
        $this->assertTrue($sides['homeIsMine']);
        $this->assertFalse($sides['awayIsMine']);
    }

    public function testOrderIsIndependentOfViewer(): void
    {
        // The whole point: the two sides come out in the same order no matter who asks.
        $asHome = FixtureViewHelper::orderedSides($this->fixture(), 1);
        $asAway = FixtureViewHelper::orderedSides($this->fixture(), 2);

        $this->assertSame($asHome['home']->name, $asAway['home']->name);
        $this->assertSame($asHome['away']->name, $asAway['away']->name);
    }

    public function testNeutralViewerOwnsNeitherSide(): void
    {
        // A spectator with no team in this match: order holds, nothing is "mine".
        $sides = FixtureViewHelper::orderedSides($this->fixture(), 999);

        $this->assertSame('Squadra Casa', $sides['home']->name);
        $this->assertFalse($sides['homeIsMine']);
        $this->assertFalse($sides['awayIsMine']);
        $this->assertFalse($sides['iAmHome']);
    }

    public function testGoalHighlightContainsScorerAssistAndScore(): void
    {
        $event = new MatchEvent([
            'type' => 'goal',
            'detail' => json_encode([
                'scorer_name' => 'Rino Androsciani',
                'assister_name' => 'Elio Cattani',
                'home_score' => 0,
                'away_score' => 3,
            ], JSON_THROW_ON_ERROR),
        ]);

        $detail = FixtureViewHelper::renderEventHighlightDetail($event);

        $this->assertStringContainsString('Rino Androsciani', $detail);
        $this->assertStringContainsString('Elio Cattani', $detail);
        $this->assertStringContainsString('0–3', $detail);
    }

    public function testSaveHighlightContainsGoalkeeperAndShooter(): void
    {
        $event = new MatchEvent([
            'type' => 'gk_save',
            'detail' => json_encode([
                'player_gk' => 'Vinícius Cancilla',
                'player_attacker' => 'Alex Graziani',
            ], JSON_THROW_ON_ERROR),
        ]);

        $detail = FixtureViewHelper::renderEventHighlightDetail($event);

        $this->assertStringContainsString('Vinícius Cancilla', $detail);
        $this->assertStringContainsString('Alex Graziani', $detail);
    }

    /** @dataProvider competitionLabelProvider */
    public function testCompetitionLabelIdentifiesDashboardMatchType(
        string $type,
        ?string $scope,
        string $expected
    ): void {
        $competition = new Competition([
            'name' => 'Competition',
            'type' => $type,
            'tier' => Competition::TIER_C,
            'group_number' => 1,
            'country_code' => $scope === CupTournament::SCOPE_CHAMPIONS
                ? CupTournament::COUNTRY_INTERNATIONAL
                : 'IT',
        ]);

        $fixture = new Fixture();
        $fixture->populateRelation('competition', $competition);

        $this->assertSame($expected, FixtureViewHelper::competitionLabel($fixture));
    }

    public static function competitionLabelProvider(): array
    {
        return [
            'league' => ['league', null, 'League · Serie C'],
            'friendly' => ['friendly', null, 'Friendly'],
            'national cup' => ['cup', 'national', 'National Cup'],
            'champions cup' => ['cup', 'champions', 'Champions Cup'],
            'playoff' => ['playoff', null, 'Playoff'],
        ];
    }
}
