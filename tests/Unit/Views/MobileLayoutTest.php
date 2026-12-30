<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use Codeception\Test\Unit;

/**
 * Issues #36 and #29: guards for the mobile layout fixes, which are CSS-only and would
 * otherwise regress silently.
 */
final class MobileLayoutTest extends Unit
{
    private function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testAmbientBackgroundIsAFixedLayerNotAFixedBodyBackground(): void
    {
        $css = $this->read('web/css/site.css');
        $this->assertStringNotContainsString('background-attachment: fixed', $css);
        $this->assertMatchesRegularExpression('/body::before\s*\{[^}]*position:\s*fixed/', $css);
        $this->assertStringNotContainsString('flex-column: column', $css);
    }

    public function testBottomNavLeavesRoomForTheFooterAndShowsAllSections(): void
    {
        $css = $this->read('web/bundles/layout/icon-nav.css');
        $this->assertStringContainsString('main.gm-has-bottom-nav ~ footer#footer', $css);
        $this->assertMatchesRegularExpression('/\.gm-bottom-nav\.is-open \.gbn-categories \{ display: grid; \}/', $css);
        $this->assertStringNotContainsString('overflow-x: auto', $css);
    }

    public function testLongUsernameIsEllipsizedInTheTopbar(): void
    {
        $css = $this->read('web/bundles/layout/icon-nav.css');
        $this->assertMatchesRegularExpression('/\.gm-who strong \{[^}]*text-overflow: ellipsis/', $css);
    }

    public function testWideTablesGetAScrollHint(): void
    {
        $this->assertStringContainsString('gm-more-right', $this->read('web/bundles/layout/app.js'));
        // issue #137: the fade is drawn on a wrapper over the edge, never as a mask-image
        $this->assertStringContainsString('.gm-scroll-edge.gm-more-right::after', $this->read('web/css/site.css'));
    }

    public function testStandingsPinPositionAndTeamSideBySide(): void
    {
        $view = $this->read('views/standing/index.php');
        $this->assertSame(2, substr_count($view, 'std-team-cell'));
        $this->assertSame(2, substr_count($view, 'std-pos-cell'));
        $this->assertStringNotContainsString('style="width: 60px;"', $view);
        $this->assertMatchesRegularExpression('/\.std-team-cell \{[^}]*left: 52px/', $this->read('web/bundles/standing/index.css'));
    }
}
