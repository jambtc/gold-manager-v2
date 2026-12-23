<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class FixtureViewAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/fixture/view.css'];
    public $depends = [LayoutAsset::class];
}
