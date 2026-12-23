<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class OpponentAnalysisAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = [
        // SIP-0281: 3D lineup; the player list remains available without WebGL.
        'bundles/fixture/opponent-pitch-3d.js',
        // SIP-0307 lot 12: "Apply" on a recommended lineup.
        'bundles/fixture/opponent-analysis.js',
    ];
    public $depends = [FixtureAnalysisAsset::class];
}
