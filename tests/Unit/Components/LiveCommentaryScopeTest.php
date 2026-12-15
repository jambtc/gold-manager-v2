<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\components\CommentaryTemplateService;
use app\components\LlmCommentary;
use app\models\Competition;
use app\models\Fixture;
use app\models\MatchEvent;
use app\models\Team;

final class LiveCommentaryScopeTest extends \Codeception\Test\Unit
{
    public function testHeadingSuspenseUsesNeutralVerbOnlyInThatContext(): void
    {
        $description = 'Elio Cattani calcia e sfiora il palo!';

        $this->assertSame(
            'Elio Cattani tira e sfiora il palo!',
            CommentaryTemplateService::harmonizeSuspenseDescription(
                'Colpo di testa imperioso sul secondo palo!',
                $description
            )
        );
        $this->assertSame(
            $description,
            CommentaryTemplateService::harmonizeSuspenseDescription(
                'Uno contro uno con il portiere!',
                $description
            )
        );
    }

    public function testAnalysisEventsHaveDistinctPersistentTypes(): void
    {
        $this->assertSame('half_time_analysis', MatchEvent::TYPE_HALF_TIME_ANALYSIS);
        $this->assertSame('full_time_analysis', MatchEvent::TYPE_FULL_TIME_ANALYSIS);
    }

    public function testHalfTimeTechnicalFallbackDoesNotRepeatScore(): void
    {
        $italian = LlmCommentary::halfTimeTechnicalFallback('Casa', 'Ospiti', 0, 1, 'it-IT');
        $english = LlmCommentary::halfTimeTechnicalFallback('Home', 'Away', 2, 2, 'en-US');

        $this->assertStringNotContainsString('0-1', $italian);
        $this->assertStringNotContainsString('1-0', $italian);
        $this->assertStringContainsString('Ospiti', $italian);
        $this->assertStringNotContainsString('2-2', $english);
        $this->assertStringContainsString('tactically balanced', $english);
    }

    public function testPhpEngineDoesNotQueueGoalEnrichment(): void
    {
        $engine = (string) file_get_contents(dirname(__DIR__, 3) . '/components/MatchEngine.php');

        $this->assertStringContainsString("in_array(\$type, ['half_time', 'full_time'], true)", $engine);
        $this->assertStringNotContainsString("in_array(\$type, ['goal', 'half_time', 'full_time'], true)", $engine);
        $this->assertStringContainsString('TYPE_HALF_TIME_ANALYSIS', $engine);
        $this->assertStringContainsString('TYPE_FULL_TIME_ANALYSIS', $engine);
    }

    public function testLiveStreamKeepsFinalTextAcrossSuspenseRerender(): void
    {
        $liveJs = (string) file_get_contents(dirname(__DIR__, 3) . '/web/bundles/fixture/live.js');

        $this->assertStringContainsString('let streamFinalTexts = {};', $liveJs);
        $this->assertStringContainsString('streamFinalTexts[eventId] = finalText;', $liveJs);
        $this->assertStringContainsString(
            'var text = hasActiveStream ? streamBuffers[eventId] : streamFinalTexts[eventId];',
            $liveJs
        );
    }

    public function testLiveStreamFallsBackToPersistentDescription(): void
    {
        $liveJs = (string) file_get_contents(dirname(__DIR__, 3) . '/web/bundles/fixture/live.js');

        $this->assertStringContainsString('ev.id && ev.commentary_stream && ev.description', $liveJs);
        $this->assertStringContainsString(
            'updateEventDescription({ id: ev.id, description: ev.description });',
            $liveJs
        );
        $this->assertStringContainsString('talent: payload.talent ?? null', $liveJs);
        $this->assertStringContainsString('player_name: payload.player_name ?? null', $liveJs);
    }

    public function testLiveInjuryKeepsPlayerIdentityAndHighlightsSubstitutionRow(): void
    {
        $root = dirname(__DIR__, 3);
        $liveJs = (string) file_get_contents($root . '/web/bundles/fixture/live.js');
        $liveCss = (string) file_get_contents($root . '/web/bundles/fixture/live.css');
        $controller = (string) file_get_contents($root . '/controllers/LiveActionController.php');
        $goEngine = (string) file_get_contents($root . '/worker-go/engine/match.go');

        // Whitespace-tolerant: gofmt realigns map keys when a neighbouring key changes.
        $this->assertMatchesRegularExpression('/"player_name":\s*playerName,\s*"injury_type":/', $goEngine);
        $this->assertStringContainsString("'injured'         => (int) \$p->injury_weeks > 0", $controller);
        $this->assertStringContainsString("'yellow_carded'   => in_array", $controller);
        $this->assertStringContainsString("'red_carded'      => in_array", $controller);
        $this->assertStringContainsString("injured ? ' is-injured'", $liveJs);
        $this->assertStringContainsString('.sub-player-card.is-injured', $liveCss);
        $this->assertStringContainsString('is-yellow-carded', $liveJs);
        $this->assertStringContainsString('is-red-carded', $liveJs);
        // Sent-off players and players already in a pending substitution cannot be picked.
        $this->assertStringContainsString("data-disabled=\"' + (redCarded || p.pending ? '1' : '0')", $liveJs);
        $this->assertStringContainsString('.sub-player-card.is-yellow-carded', $liveCss);
        $this->assertStringContainsString('.sub-player-card.is-red-carded', $liveCss);
    }

    public function testLiveDoesNotGenerateSyntheticBrowserCommentary(): void
    {
        $root = dirname(__DIR__, 3);
        $liveJs = (string) file_get_contents($root . '/web/bundles/fixture/live.js');
        $liveView = (string) file_get_contents($root . '/views/fixture/live.php');

        $this->assertStringNotContainsString('addQuietComment', $liveJs);
        $this->assertStringNotContainsString('quietPhrases', $liveView);
        $this->assertStringNotContainsString('quietPlayers', $liveView);
    }

    public function testReplayKeepsSuspenseAndFinalDescription(): void
    {
        $root = dirname(__DIR__, 3);
        $view = (string) file_get_contents($root . '/views/fixture/replay.php');
        $replayJs = (string) file_get_contents($root . '/web/bundles/fixture/replay.js');

        $this->assertStringContainsString("'suspense_text' =>", $view);
        $this->assertStringContainsString('var suspenseText = String(ev.suspense_text', $replayJs);
        $this->assertStringContainsString('class="event-suspense', $replayJs);
        $this->assertStringContainsString('class="event-description', $replayJs);
    }

    public function testPhpEnginePersistsEssentialAndDistinctAnalysisRows(): void
    {
        $suffix = uniqid('commentary_', true);
        $competition = new Competition([
            'name' => $suffix,
            'type' => 'friendly',
            'season' => 1,
            'tier' => Competition::TIER_C,
            'group_number' => 1,
            'country_code' => 'IT',
        ]);
        $this->assertTrue($competition->save(false));

        $home = $this->createCpuTeam($suffix . '_home');
        $away = $this->createCpuTeam($suffix . '_away');
        $fixture = new Fixture([
            'competition_id' => $competition->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date' => time(),
            'status' => Fixture::STATUS_PLAYING,
            'language' => 'en-US',
        ]);
        $this->assertTrue($fixture->save(false));

        try {
            $saveEvent = new \ReflectionMethod(MatchEngine::class, 'saveEvent');
            $saveEvent->setAccessible(true);
            $saveEvent->invoke(new MatchEngine(), $fixture, 45, 'half_time', 'home', null, [
                'home' => 1,
                'away' => 0,
            ]);

            $essential = MatchEvent::findOne(['fixture_id' => $fixture->id, 'type' => 'half_time']);
            $analysis = MatchEvent::findOne([
                'fixture_id' => $fixture->id,
                'type' => MatchEvent::TYPE_HALF_TIME_ANALYSIS,
            ]);

            $this->assertNotNull($essential);
            $this->assertNotNull($analysis);
            $this->assertNotSame(
                $essential->getDetailArray()['description'] ?? '',
                $analysis->getDetailArray()['description'] ?? ''
            );
            $this->assertSame(2, MatchEvent::find()->where(['fixture_id' => $fixture->id])->count());
        } finally {
            MatchEvent::deleteAll(['fixture_id' => $fixture->id]);
            Fixture::deleteAll(['id' => $fixture->id]);
            Team::deleteAll(['id' => [$home->id, $away->id]]);
            Competition::deleteAll(['id' => $competition->id]);
        }
    }

    private function createCpuTeam(string $name): Team
    {
        $team = new Team([
            'name' => $name,
            'is_cpu' => 1,
            'budget' => 0,
            'academy_budget' => 0,
            'country_code' => 'IT',
        ]);
        $this->assertTrue($team->save(false));
        return $team;
    }
}
