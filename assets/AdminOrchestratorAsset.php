<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

final class AdminOrchestratorAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/admin/orchestrator.css'];
    public $js = ['bundles/admin/orchestrator.js'];
    public $depends = [AppAsset::class];
}
