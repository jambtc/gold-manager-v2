<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * SIP-0242: formation view JS moved out of the inline heredoc into a static bundle.
 * Data is passed from the view through window.GM_FORMATION (JSON data block, see JsonGlobalsAsset).
 */
class FormationViewAsset extends AssetBundle
{
    public $sourcePath = '@app/web/bundles/formation';
    public $css = ['formation.css'];
    public $js = ['formation.js', 'formation-pitch-3d.js', 'formation-presets.js', 'formation-view-events.js'];
    public $depends = [AppAsset::class, OpponentAnalysisAsset::class, JsonGlobalsAsset::class];
}
