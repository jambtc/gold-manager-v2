<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

class SweetAlert2Asset extends AssetBundle
{
    public $basePath = '@app/web/bundles/sweetalert';
    public $baseUrl  = '@web/bundles/sweetalert';

    public $css = ['sweetalert2.min.css'];
    public $js  = ['sweetalert2.all.min.js'];

    public $depends = ['yii\web\YiiAsset'];
}
