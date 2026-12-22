<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class IconNavAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = [
        'bundles/layout/icon-nav.css',
    ];
    public $js = [
        'bundles/layout/icon-nav.js',
    ];
    public $depends = [
        AppAsset::class,
    ];
}
