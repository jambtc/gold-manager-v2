<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class StandingIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/standing/index.css'];
    public $depends = [LayoutAsset::class];
}
