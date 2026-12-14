<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class MarkingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/marking/marking.css'];
    public $js = ['bundles/fixture/opponent-pitch-3d.js', 'bundles/marking/marking.js'];
    public $depends = [AppAsset::class];
}
