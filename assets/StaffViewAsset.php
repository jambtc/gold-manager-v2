<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class StaffViewAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl  = '@web';
    public $css      = ['bundles/staff/view.css'];
    public $js       = ['bundles/staff/view.js'];
    public $depends  = [AppAsset::class];
}
