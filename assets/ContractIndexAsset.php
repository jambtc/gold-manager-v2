<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class ContractIndexAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/contract/index.css'];
    public $depends = [AppAsset::class];
}
