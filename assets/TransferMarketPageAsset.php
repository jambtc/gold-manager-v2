<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Transfer market page only (views/transfer/market.php): tab filter, auction countdowns, bid modal.
 */
final class TransferMarketPageAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/transfer/market-page.js'];
    public $depends = [TransferMarketAsset::class];
}
