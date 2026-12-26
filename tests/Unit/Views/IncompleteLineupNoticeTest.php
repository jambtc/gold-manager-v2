<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Issue #74: a team-strength value derived from a handful of starters must say so, on every
 * page that shows it, or it reads as a bug ("Team strength 15" next to a 57 average OVR).
 */
final class IncompleteLineupNoticeTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /** @return array<string,string> starters variable name per view. */
    private function views(): array
    {
        return [
            'views/site/index.php' => 'teamStarters',
            'views/formation/view.php' => 'startersCount',
            'views/friendly/index.php' => 'myStarters',
        ];
    }

    public function testNoHardcodedItalianStringsInTheFormationBundle(): void
    {
        $js = $this->source('web/bundles/formation/formation.js');
        $this->assertStringNotContainsString('Formazione incompleta', $js);
    }

    public function testNoticeIsShownOnlyBelowElevenStarters(): void
    {
        foreach (['views/site/index.php' => 'teamStarters', 'views/friendly/index.php' => 'myStarters'] as $path => $var) {
            $src = $this->source($path);
            $this->assertStringContainsString(
                "if (\${$var} < 11):",
                $src,
                "$path does not guard the notice on starters < 11"
            );
            $this->assertStringContainsString(
                "Yii::t('app', 'Incomplete lineup: {n}/11 selected', ['n' => \${$var}])",
                $src,
                "$path does not show the {n}/11 message for \${$var}"
            );
        }
    }

    public function testTacticsNoticeIsAlwaysPresentAndToggledByHidden(): void
    {
        // Tactics updates live after a save (window.applyStrength) without a page reload, so the
        // notice must exist in the DOM with a stable id and be toggled via hidden, not re-rendered.
        $src = $this->source('views/formation/view.php');
        $this->assertStringContainsString('id="lineup-warn"', $src);
        $this->assertStringContainsString('id="lineup-warn-text"', $src);
        $this->assertStringContainsString("\$startersCount < 11 ? '' : ' hidden'", $src);
        $this->assertStringContainsString(
            "Yii::t('app', 'Incomplete lineup: {n}/11 selected', ['n' => \$startersCount])",
            $src
        );
        // The JS side needs the same message, untranslated placeholder included, to update live.
        $this->assertStringContainsString("'incompleteLineup' => Yii::t('app', 'Incomplete lineup: {n}/11 selected')", $src);
    }

    public function testFormationSaveResponseForwardsStarters(): void
    {
        $controller = $this->source('controllers/FormationController.php');
        $this->assertStringContainsString("'starters' => (int) \$strength['starters']", $controller);

        $js = $this->source('web/bundles/formation/formation.js');
        $this->assertStringContainsString('st.starters', $js, 'applyStrength does not read starters from the server payload');
        $this->assertStringContainsString("getElementById('lineup-warn')", $js);
        $this->assertStringContainsString('gm.i18n.incompleteLineup', $js, 'the live update must use the translated string, not a hardcoded one');
    }

    public function testDashboardAndFriendlyLinkToCompleteTheLineupButTacticsDoesNot(): void
    {
        foreach (['views/site/index.php', 'views/friendly/index.php'] as $path) {
            $this->assertStringContainsString(
                "Yii::t('app', 'Complete the lineup')",
                $this->source($path),
                "$path is missing the link to finish the lineup"
            );
        }

        // On Tactics the manager is already on /formation/view: no link needed.
        $this->assertStringNotContainsString(
            "Yii::t('app', 'Complete the lineup')",
            $this->source('views/formation/view.php')
        );
    }

    public function testNoticeStringsAreTranslated(): void
    {
        $catalogue = require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
        foreach ([
            'Incomplete lineup: {n}/11 selected',
            'Complete the lineup',
        ] as $key) {
            $this->assertNotSame('', $catalogue[$key] ?? '', "Missing translation: $key");
        }
    }

    public function testDashboardNoticeGetsItsOwnBreathingRoomOnlyOnTheDashboard(): void
    {
        $this->assertStringContainsString('class="gm-lineup-warn dash-lineup-warn"', $this->source('views/site/index.php'));
        $this->assertStringNotContainsString('dash-lineup-warn', $this->source('views/formation/view.php'));
        $this->assertStringNotContainsString('dash-lineup-warn', $this->source('views/friendly/index.php'));
        $this->assertStringContainsString('.dash-lineup-warn', $this->source('web/bundles/site/manager-dashboard.css'));
    }

    public function testNoticeStyleComesFromTheSharedStylesheetNotInlineStyles(): void
    {
        $css = $this->source('web/css/site.css');
        $this->assertStringContainsString('.gm-lineup-warn', $css);

        foreach ($this->views() as $path => $var) {
            $src = $this->source($path);
            $this->assertDoesNotMatchRegularExpression(
                '/gm-lineup-warn[^"]*"\s+style=/',
                $src,
                "$path adds an inline style next to the lineup notice"
            );
        }
    }
}
