<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lotto 1: manager dashboard, hierarchy by urgency instead of a flat
 * stack of equal-weight cards.
 */
class ManagerDashboardAsset extends AssetBundle
{
    public $sourcePath = '@webroot/bundles/site';
    public $css = ['manager-dashboard.css'];
    public $depends = [AppAsset::class];
}
