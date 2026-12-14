<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class ProfileAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/profile';
    public $css = ['profile.css'];
    public $js  = ['profile.js'];
    public $depends = [AppAsset::class];
}
