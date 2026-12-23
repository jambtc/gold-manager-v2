<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class SitePendingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/site/pending.js'];
    public $depends = [AppAsset::class];
}
