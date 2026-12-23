<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Inline JS/CSS removal (group A: squad, tactics, player, matches): the views keep no
 * executable inline script, inline handlers, inline styles blocks or browser dialogs;
 * page values travel through data-* attributes or JSON data blocks read by the bundles.
 */
final class InlineJsGroupATest extends \Codeception\Test\Unit
{
    private const VIEWS = [
        'views/training/index.php',
        'views/formation/view.php',
        'views/player/view.php',
        'views/fixture/index.php',
        'views/fixture/live.php',
        'views/fixture/replay.php',
        'views/public/replay.php',
        'views/academy/roster.php',
        'views/academy/scouting.php',
    ];

    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testViewsHaveNoInlineJsCssOrBrowserDialogs(): void
    {
        foreach (self::VIEWS as $name) {
            $src = $this->source($name);
            $this->assertNotSame('', $src, "$name not found");
            $this->assertStringNotContainsString('registerJs(', $src, "$name registers inline JS");
            $this->assertStringNotContainsString('registerCss(', $src, "$name registers inline CSS");
            $this->assertStringNotContainsString('<style', $src, "$name has an inline style block");
            $this->assertStringNotContainsString('window.confirm', $src, "$name uses the browser dialog");
            $this->assertStringNotContainsString('data-confirm', $src, "$name uses data-confirm");
            $this->assertStringNotContainsString('alert(', $src, "$name uses the browser alert");
            $this->assertDoesNotMatchRegularExpression('/(?<![\w-])on[a-z]+\s*=\s*["\'\\\\]/i', $src, "$name has inline event handlers");
            // Only non-executable JSON data blocks are allowed.
            preg_match_all('/<script\b[^>]*>/i', $src, $tags);
            foreach ($tags[0] as $tag) {
                $this->assertStringContainsString('type="application/json"', $tag, "$name has an executable script tag: $tag");
            }
        }
    }

    public function testConfigGlobalsComeFromJsonDataBlocks(): void
    {
        $expected = [
            'views/fixture/live.php' => ['GM_LIVE_CONFIG'],
            'views/fixture/replay.php' => ['GM_REPLAY_CONFIG'],
            'views/public/replay.php' => ['GM_REPLAY_CONFIG'],
            'views/formation/view.php' => ['GM_FORMATION'],
            'views/player/view.php' => ['GM_PLAYER_HEATMAP', 'GM_PLAYER_HEATMAP_LABELS'],
            'views/training/index.php' => ['GM_TRAINING_PLAYER_CFG', 'GM_TRAINING_PROGRESS_CFG', 'GM_TRAINING_STATS_CFG'],
        ];
        foreach ($expected as $view => $globals) {
            $src = $this->source($view);
            foreach ($globals as $global) {
                $this->assertStringContainsString('data-gm-global="' . $global . '"><?= Json::htmlEncode(', $src, "$view: $global");
            }
        }

        $loader = $this->source('web/bundles/json-globals/json-globals.js');
        $this->assertStringContainsString('JSON.parse', $loader);
        $this->assertStringContainsString('/^GM_[A-Z0-9_]+$/', $loader);
        $this->assertStringNotContainsString('eval(', $loader);

        foreach (['FixtureLiveReplayAsset', 'FormationViewAsset', 'PlayerViewAsset', 'TrainingIndexAsset', 'TrainingProgressAsset', 'TrainingStatsAsset'] as $asset) {
            $this->assertStringContainsString('JsonGlobalsAsset::class', $this->source("assets/$asset.php"), "$asset must load the JSON globals first");
        }
    }

    public function testMovedHandlersAreWiredByTheBundles(): void
    {
        $formation = $this->source('views/formation/view.php');
        foreach (['data-formation-toast-close', 'data-formation-action="remove-selected"', 'data-formation-action="auto-assign"', 'data-formation-action="auto-best"', 'data-role-mode='] as $hook) {
            $this->assertStringContainsString($hook, $formation);
        }
        $events = $this->source('web/bundles/formation/formation-view-events.js');
        foreach (['list-dz-active', 'w.dropOnList(event)', 'w.tapSelect(', 'w.dragFromList(', 'w.activateRoleMode('] as $call) {
            $this->assertStringContainsString($call, $events);
        }
        $this->assertStringContainsString("getElementById('auto-lineup-btn')", $this->source('web/bundles/formation/formation.js'));
        $this->assertStringContainsString('.formation-player-fit-card', $this->source('web/bundles/formation/formation.css'));

        $training = $this->source('views/training/index.php');
        $this->assertStringContainsString('data-training-preset="balanced"', $training);
        $this->assertStringContainsString('data-training-preset="role"', $training);
        $this->assertStringContainsString('id="training-forecast-panel"', $training);
        $this->assertStringContainsString('TrainingIndexAsset::register($this)', $training);
        $trainingJs = $this->source('web/bundles/training/index.js');
        foreach (['window.updateSlider = function', 'window.selectTrainingPlayer = function', 'window.applyTrainingPreset = function', 'window._gmLoadForecast = function', 'input.trn-slider-input'] as $needle) {
            $this->assertStringContainsString($needle, $trainingJs);
        }
        $this->assertStringContainsString('.gm-preset-btn', $this->source('web/bundles/training/view.css'));

        $this->assertStringContainsString('js-player-season-select', $this->source('views/player/view.php'));
        $this->assertStringContainsString('js-player-forecast', $this->source('views/player/view.php'));
        $this->assertStringContainsString('chart.umd.min.js', $this->source('assets/PlayerTrainingAsset.php'));
        $this->assertStringNotContainsString('window.confirm', $this->source('web/bundles/player/view.js'));

        $fixture = $this->source('views/fixture/index.php');
        $this->assertStringContainsString('data-season-url=', $fixture);
        $this->assertStringContainsString('data-row-href=', $fixture);
        $this->assertStringContainsString('dataset.rowHref', $this->source('web/bundles/fixture/index.js'));

        $roster = $this->source('views/academy/roster.php');
        $this->assertStringContainsString('form="<?= Html::encode($relFrmId) ?>"', $roster);
        $this->assertStringContainsString('data-gm-confirm="<?= Html::encode($relMsg) ?>"', $roster);
        $this->assertStringContainsString('dataset.fundConfirmPrefix', $this->source('web/bundles/academy/scouting.js'));
    }
}
