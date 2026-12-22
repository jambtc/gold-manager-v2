<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $teamName */
/** @var int $bankruptAt */

use app\assets\BankruptcyIndexAsset;
use yii\helpers\Html;

BankruptcyIndexAsset::register($this);

$this->title = Yii::t('app', 'Club Bankruptcy');

$dateFormatted = $bankruptAt > 0
    ? Yii::$app->formatter->asDatetime($bankruptAt, 'php:d/m/Y H:i')
    : Yii::t('app', 'Unknown date');
?>

<div class="bkr-wrap">
    <div class="bkr-box">

        <!-- Header drammatico -->
        <div class="bkr-head">
            <div class="bkr-head-icon" aria-hidden="true"><i class="bi bi-emoji-dizzy"></i></div>
            <h1><?= Yii::t('app', 'Club Bankruptcy') ?></h1>
            <div class="bkr-head-meta">
                <?= Html::encode($teamName) ?> · <?= Html::encode($dateFormatted) ?>
            </div>
        </div>

        <!-- Riepilogo -->
        <div class="gm-card bkr-what">
            <h2>
                <i class="bi bi-exclamation-triangle text-danger"></i><?= Yii::t('app', 'What happened') ?>
            </h2>
            <p>
                <?= Yii::t('app', 'The budget of {name} collapsed below zero. The club has been taken over by CPU management.', ['name' => Html::encode($teamName)]) ?>
            </p>
            <p>
                <?= Yii::t('app', 'Your former squad is still out there — and by chance, it might be assigned to you again.') ?>
            </p>
        </div>

        <!-- Scelta -->
        <div class="gm-card bkr-choice">
            <h2><?= Yii::t('app', 'What do you want to do?') ?></h2>

            <!-- Restart -->
            <div class="bkr-opt bkr-opt-gold">
                <div class="bkr-opt-title">
                    <i class="bi bi-arrow-counterclockwise text-gold"></i><?= Yii::t('app', 'Start over with a new team') ?>
                </div>
                <p>
                    <?= Yii::t('app', 'A random Serie C team will be assigned to you. Luck decides — you might even get your old club back.') ?>
                </p>
                <?= Html::beginForm(['/bankruptcy/restart'], 'post') ?>
                    <button type="submit" class="btn btn-gold w-100">
                        <i class="bi bi-arrow-counterclockwise me-1"></i><?= Yii::t('app', 'Restart') ?>
                    </button>
                <?= Html::endForm() ?>
            </div>

            <!-- Delete account -->
            <div class="bkr-opt bkr-opt-neutral">
                <div class="bkr-opt-title">
                    <i class="bi bi-trash3 text-danger"></i><?= Yii::t('app', 'Delete account') ?>
                </div>
                <p>
                    <?= Yii::t('app', 'Your account will be permanently deactivated. Your former club may be assigned to another manager.') ?>
                </p>
                <?= Html::beginForm(['/bankruptcy/delete'], 'post', ['id' => 'deleteForm']) ?>
                    <label class="bkr-check">
                        <input type="checkbox" id="confirmDeleteCheck" name="confirm_delete" value="1">
                        <span><?= Yii::t('app', 'I understand this action is irreversible') ?></span>
                    </label>
                    <button type="submit" id="deleteBtn" class="btn btn-outline-danger w-100" disabled>
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Delete my account') ?>
                    </button>
                <?= Html::endForm() ?>
            </div>
        </div>

        <p class="bkr-foot">
            <?= Yii::t('app', 'Gold Manager · Every club has its story.') ?>
        </p>

    </div>
</div>
