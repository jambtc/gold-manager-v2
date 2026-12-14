<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class ClubInfrastructureAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/club-infrastructure';
    public $js = [
        // SIP-0271: 3D object per building card (lazy-loads Three.js once for the page).
        'club-infrastructure-3d.js',
    ];
    public $depends = [AppAsset::class];
}
