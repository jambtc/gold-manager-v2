<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\LeaguePrizeSettingsForm $model */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'League prizes');

$amount = static fn (string $attribute, string $style = 'width:9.5rem;text-align:right'): string => Html::activeInput('number', $model, $attribute, [
    'min' => 0,
    'max' => $model::MAX_AMOUNT,
    'step' => 1000,
    'inputmode' => 'numeric',
    'class' => 'ad-ctl',
    'style' => $style,
]) . Html::error($model, $attribute, ['class' => 'ad-hint', 'style' => 'color:#fca5a5;margin-top:.25rem']);
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-cash-coin" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'League prizes')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'End-of-season amounts by position and division, plus the reward for each achievement.')) ?></p>
    </div>
</div>

<?= Html::beginForm(['/admin/prizes-save'], 'post', ['style' => 'max-width:820px', 'data-track-changes' => '1']) ?>

<section class="ad-card">
    <h2><i class="bi bi-list-ol" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Position prizes by division')) ?></h2>
    <div style="overflow-x:auto">
        <table class="ad-tbl">
            <thead>
                <tr>
                    <th><?= Html::encode(Yii::t('app', 'Division')) ?></th>
                    <th class="r"><?= Html::encode(Yii::t('app', '1st place (€)')) ?></th>
                    <th class="r"><?= Html::encode(Yii::t('app', '2nd place (€)')) ?></th>
                    <th class="r"><?= Html::encode(Yii::t('app', '3rd place (€)')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ([1, 2, 3] as $tier): ?>
                <tr>
                    <td class="strong" style="color:var(--gold)"><?= Html::encode(Yii::t('app', 'Division {tier}', ['tier' => $tier])) ?></td>
                    <?php foreach ([1, 2, 3] as $pos): ?>
                    <td class="r"><?= $amount("t{$tier}p{$pos}") ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="ad-card" style="margin-top:1rem">
    <h2><i class="bi bi-award" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Achievement reward')) ?></h2>
    <label class="ad-fld ad-prize-row">
        <span><?= Html::encode(Yii::t('app', 'Cash credited when each achievement is unlocked:')) ?></span>
        <?= $amount('achievement_reward', 'width:10rem;text-align:right') ?>
        <span>€</span>
    </label>
</section>

<?php // SIP-0307 lot 13: the warning sits next to the button where the decision is taken. ?>
<div class="ad-save-bar">
    <p><i class="bi bi-megaphone" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'When a value changes, every manager receives League news.')) ?></p>
    <div class="ad-btn-row">
        <a class="ad-btn-ghost" href="<?= Url::to(['/admin/index']) ?>"><?= Html::encode(Yii::t('app', 'Cancel')) ?></a>
        <button type="submit" class="ad-btn-gold"><i class="bi bi-save" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Save and notify the League')) ?></button>
    </div>
</div>

<?= Html::endForm() ?>
