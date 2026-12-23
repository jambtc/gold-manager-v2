<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/** SIP-0307 lotto 3: scouting report page (visual coherence with the rest of the scouting lot). */
final class ScoutingReportAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/scouting/report.css'];
    public $depends = [AppAsset::class];
}
