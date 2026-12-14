<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $teamName */
/** @var int $bankruptAt */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Club Bankruptcy');

$dateFormatted = $bankruptAt > 0
    ? Yii::$app->formatter->asDatetime($bankruptAt, 'php:d/m/Y H:i')
    : Yii::t('app', 'Unknown date');
?>

<div class="d-flex align-items-center justify-content-center" style="min-height:80vh;padding:2rem 1rem">
    <div style="max-width:560px;width:100%">

        <!-- Header drammatico -->
        <div class="text-center mb-5">
            <div style="font-size:5rem;line-height:1;margin-bottom:1.5rem;filter:grayscale(1)">💀</div>
            <h1 class="fw-black mb-2" style="font-size:2rem;color:#ef4444;letter-spacing:-.02em">
                <?= Yii::t('app', 'Club Bankruptcy') ?>
            </h1>
            <div class="text-muted-gm" style="font-size:.9rem">
                <?= Html::encode($teamName) ?> · <?= Html::encode($dateFormatted) ?>
            </div>
        </div>

        <!-- Riepilogo -->
        <div class="gm-card mb-4 p-4" style="border-color:rgba(239,68,68,.3);background:rgba(239,68,68,.05)">
            <h5 class="text-white fw-bold mb-3">
                <i class="bi bi-exclamation-triangle text-danger me-2"></i><?= Yii::t('app', 'What happened') ?>
            </h5>
            <p class="text-muted-gm mb-2" style="font-size:.88rem">
                <?= Yii::t('app', 'The budget of {name} collapsed below zero. The club has been taken over by CPU management.', ['name' => Html::encode($teamName)]) ?>
            </p>
            <p class="text-muted-gm mb-0" style="font-size:.85rem">
                <?= Yii::t('app', 'Your former squad is still out there — and by chance, it might be assigned to you again.') ?>
            </p>
        </div>

        <!-- Scelta -->
        <div class="gm-card p-4 mb-4">
            <h5 class="text-white fw-bold mb-4"><?= Yii::t('app', 'What do you want to do?') ?></h5>

            <!-- Restart -->
            <div class="p-3 rounded-3 mb-3" style="background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.25)">
                <div class="fw-bold text-white mb-1" style="font-size:.92rem">
                    <i class="bi bi-arrow-counterclockwise text-gold me-2"></i><?= Yii::t('app', 'Start over with a new team') ?>
                </div>
                <p class="text-muted-gm mb-3" style="font-size:.8rem">
                    <?= Yii::t('app', 'A random Serie C team will be assigned to you. Luck decides — you might even get your old club back.') ?>
                </p>
                <?= Html::beginForm(['/bankruptcy/restart'], 'post') ?>
                    <button type="submit" class="btn btn-gold w-100">
                        <i class="bi bi-arrow-counterclockwise me-1"></i><?= Yii::t('app', 'Restart') ?>
                    </button>
                <?= Html::endForm() ?>
            </div>

            <!-- Delete account -->
            <div class="p-3 rounded-3" style="background:rgba(100,116,139,.06);border:1px solid rgba(100,116,139,.2)">
                <div class="fw-bold text-white mb-1" style="font-size:.92rem">
                    <i class="bi bi-trash3 text-danger me-2"></i><?= Yii::t('app', 'Delete account') ?>
                </div>
                <p class="text-muted-gm mb-3" style="font-size:.8rem">
                    <?= Yii::t('app', 'Your account will be permanently deactivated. Your former club may be assigned to another manager.') ?>
                </p>
                <?= Html::beginForm(['/bankruptcy/delete'], 'post', ['id' => 'deleteForm']) ?>
                    <label class="d-flex align-items-center gap-2 text-muted-gm mb-3" style="font-size:.82rem;cursor:pointer">
                        <input type="checkbox" id="confirmDeleteCheck" name="confirm_delete" value="1">
                        <span><?= Yii::t('app', 'I understand this action is irreversible') ?></span>
                    </label>
                    <button type="submit" id="deleteBtn" class="btn btn-outline-danger w-100" disabled>
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Delete my account') ?>
                    </button>
                <?= Html::endForm() ?>
            </div>
        </div>

        <p class="text-center text-muted-gm" style="font-size:.75rem">
            <?= Yii::t('app', 'Gold Manager · Every club has its story.') ?>
        </p>

    </div>
</div>

<script>
document.getElementById('confirmDeleteCheck').addEventListener('change', function () {
    document.getElementById('deleteBtn').disabled = !this.checked;
});
</script>
