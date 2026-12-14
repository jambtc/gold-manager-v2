<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\LeaguePrizeSettingsForm $model */

use yii\helpers\Html;

$this->title = Yii::t('app', 'League prizes');
?>
<div class="container" style="max-width:760px">
    <h1 class="h4 fw-bold text-white mb-1"><i class="bi bi-cash-coin text-gold me-2"></i><?= Html::encode($this->title) ?></h1>
    <p class="text-muted-gm small mb-4">
        <?= Yii::t('app', 'End-of-season amounts by position and division, plus the reward for each achievement.') ?>
        <strong><?= Yii::t('app', 'When a value changes, every manager receives League news.') ?></strong>
    </p>

    <?= Html::beginForm(['/admin/prizes-save'], 'post') ?>

    <div class="gm-card mb-3">
        <h2 class="h6 fw-bold text-white mb-3"><?= Yii::t('app', 'Position prizes by division') ?></h2>
        <div class="table-responsive">
            <table class="table table-dark table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th><?= Yii::t('app', 'Division') ?></th>
                        <th class="text-end"><?= Yii::t('app', '1st place (€)') ?></th>
                        <th class="text-end"><?= Yii::t('app', '2nd place (€)') ?></th>
                        <th class="text-end"><?= Yii::t('app', '3rd place (€)') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ([1, 2, 3] as $tier): ?>
                        <tr>
                            <td class="fw-bold text-gold"><?= Yii::t('app', 'Division {tier}', ['tier' => $tier]) ?></td>
                            <?php foreach ([1, 2, 3] as $pos): ?>
                                <td>
                                    <?php $attribute = "t{$tier}p{$pos}"; ?>
                                    <?= Html::activeInput('number', $model, $attribute, [
                                        'min' => 0,
                                        'max' => $model::MAX_AMOUNT,
                                        'step' => 1000,
                                        'inputmode' => 'numeric',
                                        'class' => 'form-control form-control-sm text-end',
                                    ]) ?>
                                    <?= Html::error($model, $attribute, ['class' => 'text-danger small mt-1']) ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="gm-card mb-3">
        <h2 class="h6 fw-bold text-white mb-3"><?= Yii::t('app', 'Achievement reward') ?></h2>
        <div class="row align-items-center g-2">
            <div class="col-auto text-muted-gm small"><?= Yii::t('app', 'Cash credited when each achievement is unlocked:') ?></div>
            <div class="col-auto">
                <?= Html::activeInput('number', $model, 'achievement_reward', [
                    'min' => 0,
                    'max' => $model::MAX_AMOUNT,
                    'step' => 1000,
                    'inputmode' => 'numeric',
                    'class' => 'form-control form-control-sm text-end',
                    'style' => 'max-width:180px',
                ]) ?>
                <?= Html::error($model, 'achievement_reward', ['class' => 'text-danger small mt-1']) ?>
            </div>
            <div class="col-auto text-muted-gm small">€</div>
        </div>
    </div>

    <div class="d-flex gap-2">
        <?= Html::submitButton('<i class="bi bi-save me-1"></i>' . Yii::t('app', 'Save and notify the League'), ['class' => 'btn btn-gold', 'encode' => false]) ?>
        <?= Html::a(Yii::t('app', 'Cancel'), ['/admin/index'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>

    <?= Html::endForm() ?>
</div>
