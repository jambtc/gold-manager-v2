<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Styles of the minimal public share layout (views/layouts/share.php).
 * No dependencies on purpose: the layout loads no app assets.
 */
final class ShareLayoutAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/share/share-layout.css'];
}
