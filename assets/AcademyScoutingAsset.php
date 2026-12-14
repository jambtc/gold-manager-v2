<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class AcademyScoutingAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/academy/scouting.css'];
    public $js = ['bundles/academy/scouting.js'];
    public $depends = [AppAsset::class];
}
