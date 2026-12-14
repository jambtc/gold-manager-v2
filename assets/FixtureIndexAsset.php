<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class FixtureIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/fixture/index.css'];
    public $js = ['bundles/fixture/index.js'];
    public $depends = [LayoutAsset::class];
}
