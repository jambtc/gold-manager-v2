<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Training page controls (sliders, player selection, presets, seasonal forecast),
 * moved out of the inline scripts of views/training/index.php. Registered after
 * TrainingProgressAsset/TrainingStatsAsset so it runs after their bundles, as before.
 */
final class TrainingIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/training/index.js'];
    // GM_TRAINING_PLAYER_CFG comes from the view JSON data block.
    public $depends = [AppAsset::class, JsonGlobalsAsset::class];
}
