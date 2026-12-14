<?php

/** @var yii\web\View $this */
/** @var app\models\CupTournament[] $cups */
/** @var array<int,bool> $canFastForward */
/** @var bool $toolsEnabled */

use app\models\CupTournament;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Cup tools');
?>
<div class="py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 fw-black mb-1"><?= Html::encode($this->title) ?></h1>
            <div class="text-muted-gm small"><?= Yii::t('app', 'Administrative fast-forward for completed source leagues. Results are deterministic and do not simulate gameplay.') ?></div>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card p-0 mb-4" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead><tr>
                <th><?= Yii::t('app', 'Cup') ?></th><th><?= Yii::t('app', 'Season') ?></th>
                <th><?= Yii::t('app', 'Round') ?></th><th><?= Yii::t('app', 'Status') ?></th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($cups as $cup): ?>
                <?php $ready = (bool) ($canFastForward[(int) $cup->id] ?? false); ?>
                <tr>
                    <td class="text-white fw-semibold"><?= Html::encode($cup->competition->name ?? ($cup->scope . ' ' . $cup->country_code)) ?></td>
                    <td><?= (int) $cup->season ?></td>
                    <td><?= (int) $cup->current_round ?> / <?= (int) $cup->total_rounds ?></td>
                    <td><span class="badge <?= $cup->status === CupTournament::STATUS_COMPLETED ? 'bg-success' : 'bg-warning text-dark' ?>"><?= Html::encode($cup->status) ?></span></td>
                    <td class="text-end pe-3">
                    <?php if ($cup->status !== CupTournament::STATUS_COMPLETED): ?>
                        <?= Html::beginForm(['/admin/complete-cup'], 'post', ['class' => 'd-inline']) ?>
                        <?= Html::hiddenInput('cup_id', (int) $cup->id) ?>
                        <?= Html::submitButton('<i class="bi bi-skip-end-fill"></i> ' . Yii::t('app', 'Complete cup'), [
                            'class' => 'btn btn-outline-danger btn-sm',
                            'disabled' => !$toolsEnabled || !$ready,
                            'title' => !$ready ? Yii::t('app', 'Complete all source league matches first.') : '',
                            'data-confirm' => Yii::t('app', 'Resolve every remaining round of this cup with deterministic results?'),
                        ]) ?>
                        <?= Html::endForm() ?>
                    <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= Html::beginForm(['/admin/run-rollover-now'], 'post') ?>
    <?= Html::submitButton('<i class="bi bi-arrow-repeat"></i> ' . Yii::t('app', 'Run season rollover now'), [
        'class' => 'btn btn-gold',
        'disabled' => !$toolsEnabled,
        'data-confirm' => Yii::t('app', 'Run rollover now for every fully completed and unblocked league?'),
    ]) ?>
    <?= Html::endForm() ?>
</div>
