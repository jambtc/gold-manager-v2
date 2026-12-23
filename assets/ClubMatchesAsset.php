<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Club matches list on the club profile (views/team/_matches.php).
 */
final class ClubMatchesAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/team-profile/club-matches.css'];
    public $depends = [AppAsset::class];
}
