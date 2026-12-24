<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Issue #38: welcome page for a new manager.
 */
class WelcomeAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/site';
    public $css = ['welcome.css'];
    public $depends = [AppAsset::class];
}
