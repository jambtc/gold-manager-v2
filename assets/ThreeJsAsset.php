<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class ThreeJsAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/three';
    public $js = ['three-0.128.0.min.js'];
}
