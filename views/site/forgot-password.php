<?php

/** @var yii\web\View $this */
/** @var string $email */
/** @var bool $sent */
/** @var string $error */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Forgot password');
?>

<div class="auth-page">
    <div class="auth-card">
        <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

        <a href="<?= Yii::$app->homeUrl ?>" class="auth-logo">
            GOLD <span>MANAGER</span>
        </a>
        <p class="auth-subtitle"><?= Yii::t('app', 'Enter your email to receive a reset link') ?></p>

        <?php if ($sent): ?>
            <div class="auth-badge auth-badge--block" role="status">
                <i class="bi bi-check-circle" aria-hidden="true"></i>
                <?= Yii::t('app', 'If an account exists for that email, a reset link has been sent.') ?>
            </div>

            <hr class="auth-divider">
            <div class="auth-footer">
                <?= Html::a('← ' . Yii::t('app', 'Back to login'), ['/site/login']) ?>
            </div>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="auth-alert" role="alert">
                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                    <?= Html::encode($error) ?>
                </div>
            <?php endif; ?>

            <?= Html::beginForm(['/site/forgot-password'], 'post') ?>
            <div class="auth-input-group">
                <label for="forgot-email" class="form-label small text-secondary"><?= Yii::t('app', 'Email') ?></label>
                <input type="email" id="forgot-email" name="email" value="<?= Html::encode($email) ?>" autocomplete="email"
                       class="form-control" placeholder="<?= Html::encode(Yii::t('app', 'your@email.com')) ?>" required autofocus>
            </div>
            <button type="submit" class="btn-auth"><?= Yii::t('app', 'Send reset link') ?></button>
            <?= Html::endForm() ?>

            <hr class="auth-divider">
            <div class="auth-footer">
                <?= Html::a('← ' . Yii::t('app', 'Back to login'), ['/site/login']) ?>
            </div>

        <?php endif; ?>

    </div>
</div>
