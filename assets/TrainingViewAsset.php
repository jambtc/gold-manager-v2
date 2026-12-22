<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class TrainingViewAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/training/view.css'];
    public $depends = [AppAsset::class];
}
