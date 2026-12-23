<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * No inline JS in the layout, site, user and misc views: code lives in web/bundles + AssetBundle,
 * dynamic values travel via data-* attributes or non-executable JSON blocks.
 */
final class InlineJsGroupCTest extends \Codeception\Test\Unit
{
    private const VIEWS = [
        'views/layouts/_header.php',
        'views/layouts/main.php',
        'views/site/index.php',
        'views/site/pending.php',
        'views/swagger/index.php',
        'views/user/settings.php',
        'views/message/thread.php',
        'views/friendly/index.php',
    ];

    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testViewsHaveNoInlineScriptHandlersOrBrowserDialogs(): void
    {
        foreach (self::VIEWS as $name) {
            $src = $this->source($name);
            $this->assertNotSame('', $src, "$name not found");
            $this->assertStringNotContainsString('registerJs(', $src, "$name registers inline JS");
            $this->assertStringNotContainsString('registerCss(', $src, "$name registers inline CSS");
            $this->assertStringNotContainsString('<style', $src, "$name has an inline style block");
            $this->assertStringNotContainsString('window.confirm', $src, "$name uses the browser dialog");
            $this->assertStringNotContainsString('data-confirm=', $src, "$name uses data-confirm");
            $this->assertStringNotContainsString('alert(', $src, "$name uses the browser alert");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $src, "$name has inline event handlers");
            // Only non-executable JSON data blocks are allowed.
            preg_match_all('/<script\b([^>]*)>/i', $src, $m);
            foreach ($m[1] as $attrs) {
                $this->assertMatchesRegularExpression('/type="application\/json"/', $attrs, "$name has an executable script");
            }
        }
    }

    public function testLayoutDataReachesTheBundles(): void
    {
        $header = $this->source('views/layouts/_header.php');
        $this->assertStringContainsString('id="gm-header-notifications-config"', $header);
        $this->assertStringContainsString('gm-header-notifications-config', $this->source('web/bundles/layout/header-notifications.js'));

        $main = $this->source('views/layouts/main.php');
        $this->assertStringContainsString('id="gm-flash-messages"', $main);
        $this->assertStringContainsString('Json::htmlEncode($flashes)', $main);
        $this->assertStringContainsString("'flash.js'", $this->source('assets/LayoutAsset.php'));
        $this->assertStringContainsString('gm-flash-messages', $this->source('web/bundles/layout/flash.js'));
    }

    public function testSitePagesUseBundles(): void
    {
        $index = $this->source('views/site/index.php');
        $this->assertStringContainsString('data-stats-url=', $index);
        $this->assertStringContainsString('guest-feature-card', $index);
        $this->assertStringContainsString('data-gm-confirm=', $index);
        $this->assertStringContainsString('dataset.statsUrl', $this->source('web/bundles/site/stats.js'));
        $this->assertStringContainsString('.guest-feature-card:hover', $this->source('web/bundles/site/guest-home.css'));

        $pending = $this->source('views/site/pending.php');
        $this->assertStringContainsString('SitePendingAsset::register', $pending);
        $this->assertStringContainsString('data-status-url=', $pending);
        $this->assertStringContainsString('bundles/site/pending.js', $this->source('assets/SitePendingAsset.php'));

        $swagger = $this->source('views/swagger/index.php');
        $this->assertStringContainsString('SwaggerAsset::register', $swagger);
        $this->assertStringContainsString('data-spec-url=', $swagger);
        $this->assertStringContainsString('bundles/swagger/index.js', $this->source('assets/SwaggerAsset.php'));
    }

    public function testConfirmationsUseTheGameModal(): void
    {
        $settings = $this->source('views/user/settings.php');
        $this->assertSame(2, substr_count($settings, 'data-gm-confirm='));

        $this->assertStringContainsString('data-report-message=', $this->source('views/message/thread.php'));
        $this->assertStringContainsString('dataset.reportMessage', $this->source('web/bundles/message/message.js'));

        $friendly = $this->source('views/friendly/index.php');
        $this->assertStringContainsString('data-send-label=', $friendly);
        $this->assertSame(2, substr_count($friendly, 'js-friendly-filter'));
        $js = $this->source('web/bundles/friendly/index.js');
        $this->assertStringContainsString('dataset.sendLabel', $js);
        $this->assertStringContainsString('friendly-filters', $js);
    }
}
