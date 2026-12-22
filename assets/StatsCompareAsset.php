<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class StatsCompareAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/stats/compare.css'];
    public $depends = [StatsSharedAsset::class];
}
