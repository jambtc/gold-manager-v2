<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Turns the view JSON data blocks (script type="application/json" data-gm-global="GM_*")
 * into the window.GM_* globals read by the page bundles, so views need no inline script.
 * Bundles that read those globals must depend on this asset.
 */
final class JsonGlobalsAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/json-globals/json-globals.js'];
}
