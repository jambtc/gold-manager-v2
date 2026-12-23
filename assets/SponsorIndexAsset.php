<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Commercial office page (views/sponsor/index.php): proposal countdowns.
 */
final class SponsorIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/sponsor/index.js'];
    public $depends = [AppAsset::class];
}
