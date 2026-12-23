<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * SIP-0307 lot 13: guards on the admin views after the redesign.
 */
final class AdminLot13ViewsTest extends \Codeception\Test\Unit
{
    /** @return array<string,string> */
    private function views(): array
    {
        $root = dirname(__DIR__, 3);
        $out = [];
        foreach (array_merge(glob($root . '/views/admin/*.php') ?: [], [$root . '/views/player/index.php']) as $file) {
            $out[basename(dirname($file)) . '/' . basename($file)] = (string) file_get_contents($file);
        }
        return $out;
    }

    public function testNoBrowserConfirmInlineScriptOrPrivateModal(): void
    {
        foreach ($this->views() as $name => $src) {
            $this->assertStringNotContainsString("'data-confirm'", $src, "$name uses data-confirm");
            $this->assertStringNotContainsString('onclick=', $src, "$name has inline handlers");
            $this->assertStringNotContainsString('<script>', $src, "$name has an inline script");
            $this->assertStringNotContainsString('class="modal', $src, "$name ships its own modal");
            $this->assertStringNotContainsString('window.confirm', $src, "$name uses the browser dialog");
        }
    }

    public function testNoBackToAdminButtonNowThatTheSideMenuExists(): void
    {
        foreach ($this->views() as $name => $src) {
            $this->assertDoesNotMatchRegularExpression("/Html::a\\([^;]*\\['\\/admin\\/index'\\], \\['class' => 'btn/", $src, "$name still has the back button");
        }
    }

    public function testDestructiveAdminActionsAskThroughTheGameDialog(): void
    {
        $views = $this->views();
        foreach (['admin/live.php', 'admin/competitions.php', 'admin/standing-health.php', 'admin/cup-tools.php', 'admin/users.php', 'admin/messages.php', 'admin/moderation.php'] as $name) {
            $this->assertStringContainsString('data-gm-confirm', $views[$name], "$name has no confirm");
        }
    }

    public function testJobsTableNeverInstantiatesQueuedObjects(): void
    {
        $src = $this->views()['admin/_jobs_table.php'];
        $this->assertStringContainsString("'allowed_classes' => false", $src);
    }

    public function testManagersViewRunsNoQueries(): void
    {
        $this->assertStringNotContainsString('::find()', $this->views()['admin/users.php']);
    }
}
