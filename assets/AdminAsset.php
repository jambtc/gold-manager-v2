<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lot 13: admin shell (bar, grouped side menu) and shared admin blocks.
 */
final class AdminAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/admin/admin.css'];
    public $js = ['bundles/admin/admin.js'];
    public $depends = [AppAsset::class, LayoutAsset::class];
}
