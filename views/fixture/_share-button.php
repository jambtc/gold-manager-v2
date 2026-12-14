<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */

// SIP-0223: renders the "Share result" button only for shareable (finished, non-youth)
// matches. Self-contained: derives the signed public URL and share text from the fixture,
// so no controller wiring is needed. Nothing is emitted for non-shareable matches.

use app\assets\ShareButtonAsset;
use app\components\MatchShareService;
use yii\helpers\Html;

if (!MatchShareService::isShareable($fixture)) {
    return;
}

ShareButtonAsset::register($this);

$shareUrl = MatchShareService::shareUrl($fixture);
?>
<div style="position:relative;">
    <button type="button"
            class="btn btn-outline-gold w-100"
            data-gm-share
            data-url="<?= Html::encode($shareUrl) ?>"
            data-copied-label="<?= Html::encode(Yii::t('app', 'Link copied')) ?>">
        <i class="bi bi-link-45deg me-1"></i><?= Yii::t('app', 'Copy result link') ?>
    </button>
</div>
