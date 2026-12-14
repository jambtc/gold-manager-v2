<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class MessageAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/message';
    public $js  = ['message.js'];
    public $depends = [AppAsset::class];
}
