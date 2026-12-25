<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use app\models\Competition;
use app\models\Fixture;
use app\models\Team;
use Yii;
use yii\web\View;

/**
 * Issue #40: public replay waits for Start, keeps the result for the end, labels its icon buttons
 * and does not promise weather/spectators that a finished match will never receive.
 */
final class PublicReplayViewTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testReplayDoesNotAutostart(): void
    {
        $page = $this->source('views/public/replay.php');
        $this->assertStringNotContainsString("'autostart'", $page);
        // SIP-0304 §3: same markup as the manager replay, from the shared partial.
        $this->assertStringContainsString("\$this->render('//fixture/_replay_shell'", $page);
        $this->assertStringContainsString("'playerUrl' => ''", $page, 'guests do not open player profiles');
        $view = $this->source('views/fixture/_replay_shell.php');
        $this->assertMatchesRegularExpression('/<button type="button" id="btn-play" class="[^"]*">/', $view, 'Start must not be disabled');
    }

    public function testResultAndScorersAreHiddenUntilTheEnd(): void
    {
        $view = $this->source('views/fixture/_replay_shell.php');
        $this->assertSame(3, substr_count($view, 'data-replay-reveal hidden'));
        $this->assertMatchesRegularExpression("/data-replay-reveal hidden>\\s*<\\?= Yii::t\\('app', 'Final result:'\\)/", $view);
        $this->assertMatchesRegularExpression('/replay-events-slot" data-replay-reveal hidden>/', $view);
        $js = $this->source('web/bundles/fixture/replay.js');
        $this->assertStringContainsString("querySelectorAll('[data-replay-reveal]')", $js);
    }

    public function testIconButtonsHaveAccessibleNames(): void
    {
        $view = $this->source('views/fixture/_replay_shell.php') . $this->source('views/public/replay.php');
        $this->assertMatchesRegularExpression("/id=\"btn-pause\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Pause'\\)\\) \\?>\"/", $view);
        $this->assertMatchesRegularExpression("/id=\"btn-reset\"[^>]*aria-label=\"<\\?= Html::encode\\(Yii::t\\('app', 'Restart'\\)\\) \\?>\"/", $view);
        $this->assertStringNotContainsString("'Updating…'", $view, 'a finished replay never updates weather');
    }

    public function testInfoCardOmitsRowsWithoutData(): void
    {
        $html = $this->renderInfoCard(null, null);
        $this->assertStringNotContainsString('id="info-weather"', $html);
        $this->assertStringNotContainsString('id="info-spectators"', $html);
        $this->assertStringContainsString('Serie Test', $html);
    }

    public function testInfoCardShowsRowsWithData(): void
    {
        $html = $this->renderInfoCard('nuvoloso <b>', '6.529');
        $this->assertStringContainsString('id="info-weather" class="text-white" style="font-size:.72rem">nuvoloso &lt;b&gt;</span>', $html);
        $this->assertStringContainsString('>6.529</span>', $html);
    }

    public function testInfoCardMarksAWeatherLabelFromTheStoredCode(): void
    {
        // SIP-0315: a label rendered from fixture.weather is in the viewer's language,
        // so the live stream (fixture language) must not overwrite it.
        $this->assertStringContainsString('data-weather-fixed="1">Rainy</span>', $this->renderInfoCard('Rainy', null, true));
        $this->assertStringNotContainsString('data-weather-fixed', $this->renderInfoCard('rainy', null));
        $js = $this->source('web/bundles/fixture/live.js');
        $this->assertStringContainsString("weatherEl.dataset.weatherFixed !== '1'", $js);
    }

    public function testReplaysPreferTheStoredWeatherCode(): void
    {
        foreach (['views/public/replay.php', 'views/fixture/replay.php'] as $path) {
            $this->assertStringContainsString(
                '$initialWeather = \app\components\MatchWeather::label($fixture->weather) ?? $initialWeather;',
                $this->source($path),
                $path
            );
        }
    }

    private function renderInfoCard(?string $weather, ?string $spectators, bool $weatherFixed = false): string
    {
        $home = new Team(['id' => 1, 'name' => 'Home']);
        $home->populateRelation('stadium', null);
        $fixture = new Fixture(['id' => 1, 'home_team_id' => 1, 'away_team_id' => 2]);
        $fixture->populateRelation('homeTeam', $home);
        $fixture->populateRelation('awayTeam', new Team(['id' => 2, 'name' => 'Away']));
        $fixture->populateRelation('competition', new Competition(['name' => 'Serie Test']));

        return (new View())->renderFile(Yii::getAlias('@app/views/fixture/_match_info_card.php'), [
            'fixture' => $fixture,
            'weatherLabel' => $weather,
            'weatherFixed' => $weatherFixed,
            'spectatorsLabel' => $spectators,
            'showLiveDebugControls' => false,
            'rivalry' => null,
        ]);
    }
}
