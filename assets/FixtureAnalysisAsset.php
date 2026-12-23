<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lot 12: layout shared by the opponent analysis and post-match analysis pages.
 */
class FixtureAnalysisAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/fixture/analysis.css'];
    public $depends = [AppAsset::class];
}
