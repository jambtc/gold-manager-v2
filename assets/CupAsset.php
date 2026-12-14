<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class CupAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/cup/cup.css'];
    public $js = ['bundles/cup/cup.js'];
    public $depends = [AppAsset::class];
}
