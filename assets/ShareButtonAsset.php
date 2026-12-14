<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0223: the "Share result" button behaviour (Web Share API + desktop fallback menu).
 */
class ShareButtonAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/share';
    public $js = ['share-button.js'];
}
