<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Issue #40 on the manager replay (/fixture/replay): same rules as the public one. It waits for
 * Start, keeps score, stats and scorers for the end, labels its icon buttons and does not promise
 * weather/spectators that a finished match will never receive.
 */
final class PrivateReplayViewTest extends \Codeception\Test\Unit
{
    private function view(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/views/fixture/replay.php');
    }

    /** SIP-0304 §3: the replay markup lives in the partial shared with the public replay. */
    private function shell(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/views/fixture/_replay_shell.php');
    }

    public function testReplayUsesTheSharedShell(): void
    {
        $this->assertStringContainsString("\$this->render('_replay_shell'", $this->view());
    }

    public function testSharedShellRendersBandTimelineLineupAndPanel(): void
    {
        $home = new \app\models\Team(['id' => 1, 'name' => 'Home <b>FC']);
        $home->populateRelation('stadium', null);
        $fixture = new \app\models\Fixture(['id' => 7, 'home_team_id' => 1, 'away_team_id' => 2, 'weather' => 'rain']);
        $fixture->populateRelation('homeTeam', $home);
        $fixture->populateRelation('awayTeam', new \app\models\Team(['id' => 2, 'name' => 'Away']));
        $fixture->populateRelation('competition', new \app\models\Competition(['name' => 'Serie Test']));
        $kit = ['crest_left' => '#112233', 'crest_right' => '#445566'];

        $html = (new \yii\web\View())->renderFile(\Yii::getAlias('@app/views/fixture/_replay_shell.php'), [
            'fixture' => $fixture,
            'kitPalette' => ['home' => $kit, 'away' => $kit, 'gk' => ['home' => $kit, 'away' => $kit]],
            'pitch' => ['cameraContext' => 'replay', 'weather' => 'rain', 'heatedPitch' => false],
            'strengthRows' => ['Overall' => [50, 57]],
            'eventsSheet' => ['home' => [], 'away' => []],
            'weatherLabel' => 'Rainy',
            'spectatorsLabel' => null,
            'viewerSide' => 'away',
            'homeScore' => 0,
            'awayScore' => 2,
            'defaultSpeedMs' => 1500,
            'panelLink' => ['label' => 'Go to report', 'icon' => 'bi-file-earmark-text', 'url' => ['/fixture/view', 'id' => 7], 'revealAtEnd' => true],
            'shieldPrefix' => 'replayShield',
            'rivalry' => null,
        ]);

        $this->assertMatchesRegularExpression('/data-replay-reveal hidden><a[^>]*gm-replay-report/', $html, 'with revealAtEnd the report link is hidden until the end');
        $this->assertStringContainsString('Home &lt;b&gt;FC', $html, 'team names are encoded');
        $this->assertStringNotContainsString('Home <b>FC', $html);
        $this->assertStringContainsString('id="replay-track" role="slider"', $html);
        $this->assertStringContainsString('id="replay-lineup-field"', $html);
        $this->assertStringContainsString('data-lineup-side="away" aria-pressed="true"', $html, 'the viewer sees their own team first');
        $this->assertStringContainsString('gm-replay-team-away is-viewer', $html);
        $this->assertStringContainsString('class="bi bi-cloud-rain-heavy"', $html);
        $this->assertStringContainsString('data-weather="rain"', $html);
        $this->assertStringContainsString('data-speed-ms="1500">1×', $html);
        $this->assertSame(0, substr_count($html, 'class="gm-card'), 'no card nested in the band, stage or panel');
    }

    public function testReplayWaitsForStart(): void
    {
        $this->assertStringNotContainsString("'autostart'", $this->view());
        $view = $this->shell();
        $this->assertMatchesRegularExpression('/<button type="button" id="btn-play" class="[^"]*">/', $view, 'Start must not be disabled');
    }

    public function testFinalResultScorersAndShootoutAreHiddenUntilTheEnd(): void
    {
        $view = $this->shell();
        $this->assertSame(4, substr_count($view, 'data-replay-reveal hidden'));
        $this->assertMatchesRegularExpression("/data-replay-reveal hidden>\\s*<\\?= Yii::t\\('app', 'Final result:'\\)/", $view);
        $this->assertMatchesRegularExpression('/class="replay-events-slot" data-replay-reveal hidden>/', $view);
        $this->assertMatchesRegularExpression("/data-replay-reveal hidden><\\?= Html::encode\\(Yii::t\\('app', 'Penalties \\{home\\}-\\{away\\}'/", $view);
    }

    public function testScoreboardAndStatsStartFromZero(): void
    {
        $view = $this->shell();
        $this->assertStringContainsString('<span id="home-score">0</span>:<span id="away-score">0</span>', $view);
        $this->assertStringContainsString('<span id="match-minute">0</span>', $view);
        // #139: saves and shots off target are per side, like goals.
        $this->assertStringNotContainsString('id="stat-saves"', $view);
        $this->assertStringNotContainsString('id="stat-near"', $view);
        foreach (['stat-home-goals', 'stat-away-goals', 'stat-home-saves', 'stat-away-saves', 'stat-home-near', 'stat-away-near'] as $id) {
            $this->assertMatchesRegularExpression('/id="' . $id . '" class="[^"]*">0<\/span>/', $view, $id);
        }
        $this->assertStringContainsString('<span id="stat-minute" class="text-muted-gm">—</span>', $view);
        $this->assertStringNotContainsString('$state->home_score', $view . $this->view());
        $this->assertStringNotContainsString("'IN ATTESA'", $view);
    }

    public function testNoPermanentUpdatingPlaceholder(): void
    {
        $view = $this->view();
        $this->assertStringNotContainsString("'Updating…'", $view, 'a finished replay never updates weather');
        $this->assertStringContainsString('$weatherLabel = $initialWeather ?: null;', $view);
        $this->assertMatchesRegularExpression('/\$spectatorsLabel = .*: null;/', $view);
        $this->assertStringContainsString("\$seedEvent->type !== 'pre_match'", $view, 'weather comes from the pre_match detail');
    }

    public function testIconButtonsHaveAccessibleNames(): void
    {
        $view = $this->shell();
        $this->assertMatchesRegularExpression("/id=\"btn-pause\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Pause'\\)\\) \\?>\"/", $view);
        $this->assertMatchesRegularExpression("/id=\"btn-reset\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Restart'\\)\\) \\?>\"/", $view);
        $this->assertStringNotContainsString("'fascia sx'", $view);
    }
}
