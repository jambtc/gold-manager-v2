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

    public function testReplayWaitsForStart(): void
    {
        $view = $this->view();
        $this->assertStringNotContainsString("'autostart'", $view);
        $this->assertMatchesRegularExpression('/<button type="button" id="btn-play" class="[^"]*">/', $view, 'Start must not be disabled');
    }

    public function testFinalResultScorersAndShootoutAreHiddenUntilTheEnd(): void
    {
        $view = $this->view();
        $this->assertSame(3, substr_count($view, 'data-replay-reveal hidden'));
        $this->assertMatchesRegularExpression("/data-replay-reveal hidden>\\s*<\\?= Yii::t\\('app', 'Final result:'\\)/", $view);
        $this->assertMatchesRegularExpression('/class="replay-events-slot" data-replay-reveal hidden>/', $view);
        $this->assertMatchesRegularExpression("/data-replay-reveal hidden><\\?= Html::encode\\(Yii::t\\('app', 'Penalties \\{home\\}-\\{away\\}'/", $view);
    }

    public function testScoreboardAndStatsStartFromZero(): void
    {
        $view = $this->view();
        $this->assertStringContainsString('<span id="home-score">0</span>:<span id="away-score">0</span>', $view);
        $this->assertStringContainsString('<span id="match-minute">0</span>', $view);
        foreach (['stat-home-goals', 'stat-away-goals', 'stat-saves', 'stat-near'] as $id) {
            $this->assertMatchesRegularExpression('/id="' . $id . '" class="[^"]*">0<\/span>/', $view, $id);
        }
        $this->assertStringContainsString('<span id="stat-minute" class="text-muted-gm">—</span>', $view);
        $this->assertStringNotContainsString('$state->home_score', $view);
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
        $view = $this->view();
        $this->assertMatchesRegularExpression("/id=\"btn-pause\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Pause'\\)\\) \\?>\"/", $view);
        $this->assertMatchesRegularExpression("/id=\"btn-reset\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Restart'\\)\\) \\?>\"/", $view);
        $this->assertStringNotContainsString("'fascia sx'", $view);
    }
}
