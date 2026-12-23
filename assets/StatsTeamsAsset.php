<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class StatsTeamsAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/stats/teams.css'];
    public $depends = [StatsSharedAsset::class];
}
