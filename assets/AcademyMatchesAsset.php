<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class AcademyMatchesAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/academy/matches.css'];
    public $depends = [AppAsset::class];
}
