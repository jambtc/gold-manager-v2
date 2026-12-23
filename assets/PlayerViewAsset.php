<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class PlayerViewAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    // SIP-0307 lotto 3: player card layout (actions zone).
    public $css = ['bundles/player/view.css'];
    public $js = [
        'bundles/player/view.js',
        // SIP-0281: 3D heatmap with a non-graphical alternative.
        'bundles/player/pitch-heatmap-3d.js',
    ];
    // GM_PLAYER_HEATMAP(_LABELS) come from the view JSON data blocks.
    public $depends = [AppAsset::class, JsonGlobalsAsset::class];
}
