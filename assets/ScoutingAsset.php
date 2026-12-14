<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class ScoutingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/scouting/index.css'];
    public $js = ['bundles/scouting/index.js'];
    public $depends = [AppAsset::class];
}
