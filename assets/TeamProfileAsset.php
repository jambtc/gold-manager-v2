<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class TeamProfileAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/team-profile/profile.css'];
    public $depends = [AppAsset::class];
}
