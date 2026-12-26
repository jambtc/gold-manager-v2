<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;
use app\assets\SweetAlert2Asset;

class LayoutAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/layout';
    public $css = ['pwa.css'];
    public $js = ['app.js', 'pwa.js', 'flash.js'];
    public $depends = [AppAsset::class, SweetAlert2Asset::class];
}
