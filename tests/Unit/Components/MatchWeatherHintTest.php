<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchWeather;
use Yii;

/**
 * SIP-0315 phase 4: the forecast hint is read from the engine tables, so what the
 * manager is told can never differ from what the match does.
 */
final class MatchWeatherHintTest extends \Codeception\Test\Unit
{
    private string $language = 'en-US';

    protected function _before(): void
    {
        $this->language = Yii::$app->language;
        Yii::$app->language = 'en-US';
    }

    protected function _after(): void
    {
        Yii::$app->language = $this->language;
    }

    public function testEveryCodeHasAnIcon(): void
    {
        foreach (MatchWeather::CODES as $code) {
            $this->assertNotNull(MatchWeather::icon($code), $code);
        }
        $this->assertNull(MatchWeather::icon(null));
        $this->assertNull(MatchWeather::icon('snowstorm'));
    }

    public function testTacticLabelsCoverEveryTacticInTheTable(): void
    {
        $labels = MatchWeather::tacticLabels();
        $this->assertCount(8, $labels);
        foreach (MatchWeather::TACTIC_MULTIPLIERS as $row) {
            foreach (array_keys($row) as $tactic) {
                $this->assertArrayHasKey($tactic, $labels);
            }
        }
    }

    public function testHintIsDerivedFromTheTable(): void
    {
        $labels = MatchWeather::tacticLabels();
        foreach (MatchWeather::CODES as $code) {
            $hint = MatchWeather::tacticHint($code);
            $this->assertNotNull($hint);
            $row = MatchWeather::TACTIC_MULTIPLIERS[$code] ?? [];
            $up = [];
            $down = [];
            foreach ($row as $tactic => $multiplier) {
                if ($multiplier > 1.0) {
                    $up[] = $labels[$tactic];
                } elseif ($multiplier < 1.0) {
                    $down[] = $labels[$tactic];
                }
            }
            if (MatchWeather::offsideTrapMultiplier($code) < 1.0) {
                $down[] = Yii::t('app', 'Offside Trap');
            }
            $this->assertSame($up, $hint['favoured'], $code);
            $this->assertSame($down, $hint['penalised'], $code);
            $this->assertSame(MatchWeather::label($code), $hint['label']);
            $this->assertSame(MatchWeather::icon($code), $hint['icon']);
        }
    }

    public function testRainFavoursPressingAndPenalisesPossession(): void
    {
        $hint = MatchWeather::tacticHint(MatchWeather::RAIN);
        $this->assertSame(['Pressing'], $hint['favoured']);
        $this->assertContains('Ball Possession', $hint['penalised']);
        $this->assertFalse($hint['heated']);
    }

    public function testOvercastHasNoEffectAndUnknownHasNoHint(): void
    {
        $hint = MatchWeather::tacticHint(MatchWeather::OVERCAST, true);
        $this->assertSame([], $hint['favoured']);
        $this->assertSame([], $hint['penalised']);
        $this->assertFalse($hint['heated']);
        $this->assertNull(MatchWeather::tacticHint(null));
        $this->assertNull(MatchWeather::tacticHint('snowstorm'));
    }

    public function testHeatedNoteOnlyForRainAndCold(): void
    {
        $this->assertTrue(MatchWeather::tacticHint(MatchWeather::RAIN, true)['heated']);
        $this->assertTrue(MatchWeather::tacticHint(MatchWeather::COLD, true)['heated']);
        $this->assertFalse(MatchWeather::tacticHint(MatchWeather::FOG, true)['heated']);
        $this->assertFalse(MatchWeather::tacticHint(MatchWeather::SUNNY, true)['heated']);
        $this->assertFalse(MatchWeather::tacticHint(MatchWeather::COLD, false)['heated']);
    }

    public function testPartialRendersHintInItalian(): void
    {
        Yii::$app->language = 'it-IT';
        $html = Yii::$app->view->renderFile(
            '@app/views/fixture/_weather_hint.php',
            ['hint' => MatchWeather::tacticHint(MatchWeather::RAIN, true)]
        );
        $this->assertStringContainsString('Meteo previsto: Piovoso', $html);
        $this->assertStringContainsString('Tattiche favorite', $html);
        $this->assertStringContainsString('Possesso palla', $html);
        $this->assertStringContainsString('campo riscaldato', $html);
        $this->assertStringContainsString('bi-cloud-rain-heavy', $html);
    }

    public function testPartialRendersNoEffectLine(): void
    {
        $html = Yii::$app->view->renderFile(
            '@app/views/fixture/_weather_hint.php',
            ['hint' => MatchWeather::tacticHint(MatchWeather::OVERCAST)]
        );
        $this->assertStringContainsString('No effect on tactics.', $html);
        $this->assertStringNotContainsString('<dl', $html);
    }
}
