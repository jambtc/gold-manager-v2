<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class TeamViewAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/team/view.css'];
    public $js = ['bundles/team/view.js'];
    public $depends = [AppAsset::class];
}
