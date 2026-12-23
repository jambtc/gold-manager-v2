<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lotto 11: site/objectives (obiettivi, missioni, achievement, reputazione).
 */
class SiteObjectivesAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/site/objectives.css'];
    public $depends = [AppAsset::class];
}
