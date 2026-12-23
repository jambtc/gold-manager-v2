<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Player card: training history chart, season selector and seasonal forecast
 * (moved out of the inline scripts of views/player/view.php).
 */
final class PlayerTrainingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = [
        'https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js',
        'bundles/player/training-chart.js',
        'bundles/player/forecast.js',
    ];
    public $depends = [AppAsset::class];
}
