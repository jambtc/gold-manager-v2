<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class StatsSharedAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/stats/shared.css'];
    public $depends = [LayoutAsset::class];
}
