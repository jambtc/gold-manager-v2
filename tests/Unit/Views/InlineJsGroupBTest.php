<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Market, finance and club views: no inline JS/CSS and no browser dialogs; scripts live in bundles.
 */
final class InlineJsGroupBTest extends \Codeception\Test\Unit
{
    private const VIEWS = [
        'views/transfer/market.php',
        'views/transfer/loans.php',
        'views/transfer/listing.php',
        'views/bank/index.php',
        'views/sponsor/index.php',
        'views/stadium/view.php',
        'views/staff/view.php',
        'views/club-infrastructure/_building_card.php',
        'views/contract/index.php',
        'views/contract/view.php',
    ];

    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testViewsHaveNoInlineScriptsStylesOrBrowserDialogs(): void
    {
        foreach (self::VIEWS as $name) {
            $src = $this->source($name);
            $this->assertNotSame('', $src, "$name not found");
            $this->assertStringNotContainsString('registerJs(', $src, "$name registers inline JS");
            $this->assertStringNotContainsString('registerCss(', $src, "$name registers inline CSS");
            $this->assertStringNotContainsString('<style', $src, "$name has an inline style block");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $src, "$name has inline event handlers");
            $this->assertStringNotContainsString('window.confirm', $src, "$name uses the browser dialog");
            $this->assertStringNotContainsString('data-confirm', $src, "$name uses data-confirm");
            $this->assertStringNotContainsString('alert(', $src, "$name uses the browser alert");
            $this->assertStringNotContainsString('gmConfirm(', $src, "$name calls gmConfirm inline");
            // Only non-executable JSON data blocks are allowed.
            preg_match_all('/<script\b[^>]*>/i', $src, $tags);
            foreach ($tags[0] as $tag) {
                $this->assertStringContainsString('type="application/json"', $tag, "$name has an executable script: $tag");
            }
        }
    }

    public function testConfirmationsUseTheGameModal(): void
    {
        $expected = [
            'views/transfer/market.php' => 2,
            'views/transfer/loans.php' => 4,
            'views/transfer/listing.php' => 2,
            'views/sponsor/index.php' => 2,
            'views/stadium/view.php' => 5,
            'views/staff/view.php' => 1,
            'views/club-infrastructure/_building_card.php' => 3,
            'views/contract/index.php' => 2,
            'views/contract/view.php' => 3,
        ];
        foreach ($expected as $name => $count) {
            $this->assertSame($count, substr_count($this->source($name), 'data-gm-confirm="'), "$name confirm count");
        }
        // The old form-level confirm handler is gone with its last users.
        $this->assertStringNotContainsString('data-market-confirm-form', $this->source('web/bundles/transfer/market.js'));
    }

    public function testPageScriptsAreRegisteredThroughBundles(): void
    {
        $pairs = [
            'views/transfer/market.php' => ['TransferMarketPageAsset::register', 'assets/TransferMarketPageAsset.php', 'bundles/transfer/market-page.js'],
            'views/transfer/loans.php' => ['TransferLoansAsset::register', 'assets/TransferLoansAsset.php', 'bundles/transfer/loans.js'],
            'views/bank/index.php' => ['BankIndexAsset::register', 'assets/BankIndexAsset.php', 'bundles/bank/index.js'],
            'views/sponsor/index.php' => ['SponsorIndexAsset::register', 'assets/SponsorIndexAsset.php', 'bundles/sponsor/index.js'],
            'views/staff/view.php' => ['StaffViewAsset::register', 'assets/StaffViewAsset.php', 'bundles/staff/view.js'],
        ];
        foreach ($pairs as $view => [$register, $asset, $js]) {
            $this->assertStringContainsString($register, $this->source($view), "$view does not register its asset");
            $this->assertStringContainsString($js, $this->source($asset), "$asset does not load $js");
            $this->assertFileExists(dirname(__DIR__, 3) . '/web/' . $js);
        }
        $this->assertStringContainsString("'stadium.js'", $this->source('assets/StadiumAsset.php'));
    }

    public function testDynamicValuesReachTheBundlesAsData(): void
    {
        $bank = $this->source('views/bank/index.php');
        $this->assertStringContainsString('id="bank-config"', $bank);
        $this->assertStringContainsString('Json::htmlEncode($bankConfig)', $bank);
        $this->assertStringContainsString("getElementById('bank-config')", $this->source('web/bundles/bank/index.js'));

        $stadium = $this->source('views/stadium/view.php');
        $this->assertStringContainsString('id="stadium-3d-data"', $stadium);
        $this->assertStringContainsString('data-repair-mode-input=', $stadium);
        $stadiumJs = $this->source('web/bundles/stadium/stadium.js');
        foreach (['GM_STADIUM_LEVEL', 'GM_STADIUM_AMENITIES', 'GM_STADIUM_INFRASTRUCTURE', 'stadium-3d-data', 'comp-slider', 'friendly-slider'] as $needle) {
            $this->assertStringContainsString($needle, $stadiumJs);
        }

        $this->assertStringContainsString('data-tab-id=', $this->source('views/transfer/market.php'));
        $this->assertStringContainsString("getElementById('filter-tab')", $this->source('web/bundles/transfer/market-page.js'));
        $this->assertStringContainsString('data-open-tab="market-tab"', $this->source('views/staff/view.php'));
    }
}
