<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0307 lotto 2: layout of the formation right column (primary controls + collapsible
 * "Advanced settings"). Kept apart from FormationViewAsset so the SIP-0242 3D pitch bundle
 * is untouched.
 */
class FormationControlsAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $css = ['bundles/formation-controls/controls.css'];
    public $js = ['bundles/formation-controls/controls.js'];
    public $depends = [FormationViewAsset::class];
}
