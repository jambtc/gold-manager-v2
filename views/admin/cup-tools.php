<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\CupTournament[] $cups */
/** @var array<int,bool> $canFastForward */
/** @var bool $toolsEnabled */

use app\models\CupTournament;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Cup tools');
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-diagram-3" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Cup tools')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Administrative fast-forward for completed source leagues. Results are deterministic and do not simulate gameplay.')) ?></p>
    </div>
</div>

<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead><tr>
            <th><?= Html::encode(Yii::t('app', 'Cup')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Season')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Round')) ?></th>
            <th><?= Html::encode(Yii::t('app', 'Status')) ?></th>
            <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($cups as $cup): ?>
            <?php
            $ready = (bool) ($canFastForward[(int) $cup->id] ?? false);
            $completed = $cup->status === CupTournament::STATUS_COMPLETED;
            ?>
            <tr>
                <td class="strong"><?= Html::encode($cup->competition->name ?? ($cup->scope . ' ' . $cup->country_code)) ?></td>
                <td class="c"><?= (int) $cup->season ?></td>
                <td class="c"><?= (int) $cup->current_round ?> / <?= (int) $cup->total_rounds ?></td>
                <td><span class="ad-st <?= $completed ? 'ok' : 'warn' ?>"><?= Html::encode($completed ? Yii::t('app', 'Completed') : Yii::t('app', 'In progress')) ?></span></td>
                <td class="acts">
                <?php if (!$completed): ?>
                    <?php if (!$ready): ?>
                        <span class="ad-hint"><?= Html::encode(Yii::t('app', 'Complete all source league matches first.')) ?></span>
                    <?php endif; ?>
                    <?= Html::beginForm(['/admin/complete-cup'], 'post') ?>
                    <?= Html::hiddenInput('cup_id', (int) $cup->id) ?>
                    <?= Html::submitButton('<i class="bi bi-skip-end-fill" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Complete cup')), [
                        'class' => 'ad-btn-mini danger',
                        'disabled' => !$toolsEnabled || !$ready,
                        'data-gm-confirm' => Yii::t('app', 'Resolve every remaining round of this cup with deterministic results?'),
                    ]) ?>
                    <?= Html::endForm() ?>
                <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<section class="ad-danger-zone" aria-labelledby="ad-dz-h">
    <div>
        <h2 id="ad-dz-h"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Irreversible actions')) ?></h2>
        <p><?= Html::encode(Yii::t('app', 'Runs the rollover for every fully completed and unblocked league: closes the season, applies promotions and relegations.')) ?></p>
    </div>
    <?= Html::beginForm(['/admin/run-rollover-now'], 'post') ?>
    <?= Html::submitButton('<i class="bi bi-arrow-repeat" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Run season rollover now')), [
        'class' => 'ad-btn-danger',
        'disabled' => !$toolsEnabled,
        'data-gm-confirm' => Yii::t('app', 'Run rollover now for every fully completed and unblocked league?'),
    ]) ?>
    <?= Html::endForm() ?>
</section>
