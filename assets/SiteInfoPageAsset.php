<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lotto 11: pagine informative raggiungibili anche da ospite
 * (site/manual, site/privacy).
 */
class SiteInfoPageAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/site/info-pages.css'];
    public $depends = [AppAsset::class];
}
