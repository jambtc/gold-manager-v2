<?php

/** @var yii\web\View $this */
/** @var string $token */
/** @var string $error */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Reset password');
?>

<div class="auth-page">
    <div class="auth-card">
        <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

        <a href="<?= Yii::$app->homeUrl ?>" class="auth-logo">
            GOLD <span>MANAGER</span>
        </a>
        <p class="auth-subtitle"><?= Yii::t('app', 'Choose your new password') ?></p>

        <?php if ($error !== ''): ?>
            <div class="auth-alert" role="alert">
                <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                <?= Html::encode($error) ?>
            </div>
        <?php endif; ?>

        <?= Html::beginForm(['/site/reset-password', 'token' => $token], 'post') ?>
        <div class="auth-input-group">
            <label for="reset-password" class="form-label small text-secondary">
                <?= Yii::t('app', 'New password') ?> <span class="auth-label-hint"><?= Yii::t('app', '(minimum 6 characters)') ?></span>
            </label>
            <input type="password" id="reset-password" name="password" class="form-control" placeholder="••••••••" autocomplete="new-password" required autofocus>
        </div>
        <div class="auth-input-group">
            <label for="reset-password-confirm" class="form-label small text-secondary"><?= Yii::t('app', 'Confirm password') ?></label>
            <input type="password" id="reset-password-confirm" name="passwordConfirm" class="form-control" placeholder="••••••••" autocomplete="new-password" required>
        </div>
        <button type="submit" class="btn-auth"><?= Yii::t('app', 'Set new password') ?></button>
        <?= Html::endForm() ?>

        <hr class="auth-divider">
        <div class="auth-footer">
            <?= Html::a('← ' . Yii::t('app', 'Back to login'), ['/site/login']) ?>
        </div>

    </div>
</div>
