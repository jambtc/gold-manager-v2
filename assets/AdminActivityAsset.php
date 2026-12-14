<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class AdminActivityAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/admin/activity.css'];
    public $js = ['bundles/admin/activity.js'];
    public $depends = [AppAsset::class];
}
