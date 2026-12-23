<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class FixtureLiveReplayAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = [
        'bundles/fixture/live-replay-common.css',
    ];
    public $js = [
        'bundles/fixture/live-replay-common.js',
    ];
    public $cssOptions = ['appendTimestamp' => true];
    public $jsOptions = ['appendTimestamp' => true];
    public $depends = [
        AppAsset::class,
        // GM_LIVE_CONFIG / GM_REPLAY_CONFIG come from the view JSON data blocks.
        JsonGlobalsAsset::class,
    ];
}
