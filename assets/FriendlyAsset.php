<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class FriendlyAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/friendly/index.css'];
    public $js = ['bundles/friendly/index.js'];
    public $depends = [LayoutAsset::class];
}
