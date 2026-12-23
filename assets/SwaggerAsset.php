<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Swagger UI page (views/swagger/index.php, standalone swagger_layout).
 * Swagger UI comes from the same CDN the page used before; the init code is local.
 */
final class SwaggerAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = [
        'https://unpkg.com/swagger-ui-dist@5/swagger-ui.css',
        'bundles/swagger/swagger-layout.css',
    ];
    public $js = [
        'https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js',
        'bundles/swagger/index.js',
    ];
}
