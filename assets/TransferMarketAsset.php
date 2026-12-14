<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class TransferMarketAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/transfer/market.css'];
    public $js = ['bundles/transfer/market.js'];
    public $depends = [AppAsset::class];
}
