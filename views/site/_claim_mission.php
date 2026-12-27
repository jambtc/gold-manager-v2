<?php

/**
 * #89: "Claim" button for one completed daily mission (POST, CSRF-protected).
 *
 * @var yii\web\View $this
 * @var string $code     mission code
 * @var string $label    mission label, for the accessible name
 * @var int    $amount   reward in euro
 * @var string $return   'dashboard' or 'objectives'
 */

use yii\helpers\Html;

$amountText = number_format($amount, 0, ',', '.');
?>
<?= Html::beginForm(['/site/claim-mission'], 'post', ['class' => 'claim-form']) ?>
    <?= Html::hiddenInput('code', $code) ?>
    <?= Html::hiddenInput('return', $return) ?>
    <button type="submit" class="btn btn-gold btn-sm btn-claim"
            aria-label="<?= Html::encode(Yii::t('app', 'Claim €{amount} for "{mission}"', ['amount' => $amountText, 'mission' => $label])) ?>">
        <?= Html::encode(Yii::t('app', 'Claim €{amount}', ['amount' => $amountText])) ?>
    </button>
<?= Html::endForm() ?>
