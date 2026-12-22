<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class StadiumAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/stadium';
    public $css = ['view.css'];
    public $js = [
        'stadium.js',
        // Shared infrastructure builders load before the stadium campus scene.
        'stadium-3d.js',
    ];
    public $depends = [AppAsset::class, ClubInfrastructureAsset::class];
}
