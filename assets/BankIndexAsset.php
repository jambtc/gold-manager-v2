<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class BankIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/bank/index.css'];
    public $js = ['bundles/bank/index.js'];
    public $depends = [AppAsset::class];
}
