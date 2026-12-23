<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * SIP-0307 lot 12: guards on the match analysis and man marking views after the redesign.
 */
final class MatchAnalysisLot12ViewsTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /** @return array<string,string> */
    private function views(): array
    {
        $out = [];
        foreach (['views/fixture/opponent-analysis.php', 'views/fixture/post-match-analysis.php', 'views/marking/index.php'] as $path) {
            $out[$path] = $this->source($path);
        }
        return $out;
    }

    public function testNoInlineScriptHandlersStylesOrBrowserDialogs(): void
    {
        foreach ($this->views() as $name => $src) {
            $this->assertStringNotContainsString('onclick=', $src, "$name has inline handlers");
            $this->assertStringNotContainsString('<script>', $src, "$name has an inline script");
            $this->assertStringNotContainsString('registerJs(', $src, "$name registers inline JS");
            $this->assertStringNotContainsString('registerCss(', $src, "$name registers inline CSS");
            $this->assertStringNotContainsString('alert(', $src, "$name uses the browser alert");
            $this->assertStringNotContainsString('window.confirm', $src, "$name uses the browser dialog");
        }
    }

    public function testOpponentAnalysisApplyIsWiredByTheBundle(): void
    {
        $view = $this->source('views/fixture/opponent-analysis.php');
        $this->assertStringContainsString('data-apply-module=', $view);
        $this->assertStringContainsString('id="lineup-apply-status"', $view);
        $this->assertStringContainsString('id="oa-pitch-data"', $view);
        $this->assertStringContainsString('Json::htmlEncode($pitchData)', $view);
        // The raw request status (idle/pending/ready) is no longer printed as a badge.
        $this->assertStringNotContainsString('Html::encode($requestStatus)', $view);

        $js = $this->source('web/bundles/fixture/opponent-analysis.js');
        $this->assertStringContainsString('csrfParam', $js);
        $this->assertStringNotContainsString('alert(', $js);
        $this->assertStringContainsString('bundles/fixture/opponent-analysis.js', $this->source('assets/OpponentAnalysisAsset.php'));
    }

    public function testPostMatchFactsShowTheHomeShare(): void
    {
        $view = $this->source('views/fixture/post-match-analysis.php');
        $this->assertStringContainsString('FixtureAnalysisAsset::register', $view);
        $this->assertStringContainsString("' style=\"--h:' . \$share . '\"'", $view);
        $this->assertStringContainsString('$measured', $view);
        // "Attempts" also means negotiation attempts in the catalogue: shots use their own key.
        $this->assertStringNotContainsString("'Attempts'", $view);
    }

    public function testMarkingShowsThreeSlotsAndNumberedSteps(): void
    {
        $view = $this->source('views/marking/index.php');
        $this->assertStringContainsString('for ($i = 0; $i < 3; $i++)', $view);
        $this->assertStringContainsString('id="marking-next-slot"', $view);
        $this->assertStringContainsString('class="mk-step"', $view);
        $this->assertStringNotContainsString('id="marking-pitches"', $view);
    }

    public function testCatalogueHasNoDuplicateAttemptsKey(): void
    {
        $catalogue = $this->source('messages/it-IT/app.php');
        $this->assertSame(1, substr_count($catalogue, "    'Attempts' =>"));
        $messages = require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
        foreach (['Active markings', 'Expert comment', 'Opponent setup', 'Free slot', 'Detailed read'] as $key) {
            $this->assertNotSame('', $messages[$key] ?? '', "missing translation: $key");
        }
    }
}
