<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class DashboardAsset extends AssetBundle
{
    public $sourcePath = '@webroot/bundles/site';
    public $css = ['guest-home.css'];
    public $js = ['stats.js'];
    public $depends = [AppAsset::class];
}
