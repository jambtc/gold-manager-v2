<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class StatsRankingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/stats/ranking.css'];
    public $depends = [StatsSharedAsset::class];
}
