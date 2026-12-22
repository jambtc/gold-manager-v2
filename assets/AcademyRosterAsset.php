<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class AcademyRosterAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/academy/roster.css'];
    public $js = ['bundles/academy/roster.js'];
    public $depends = [AppAsset::class];
}
