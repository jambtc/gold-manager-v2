<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class HallOfFameAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/hall-of-fame';
    public $css = ['hall-of-fame.css'];
    public $js = ['trophy-3d.js'];
    public $depends = [AppAsset::class, ThreeJsAsset::class];
}
