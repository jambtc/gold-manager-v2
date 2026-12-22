<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class BankruptcyIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/bankruptcy/index.css'];
    public $js = ['bundles/bankruptcy/index.js'];
    public $depends = [AppAsset::class];
}
