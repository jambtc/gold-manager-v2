<?php

/** @var yii\web\View $this */
/** @var string $email */
/** @var bool $sent */
/** @var string $error */

use yii\helpers\Html;
use yii\helpers\Json;

$this->title = Yii::t('app', 'Forgot password');
?>

<?php if ($sent): ?>
    <?php
    $this->registerJs(
        "Swal.fire({icon:'success',toast:true,position:'top-end',showConfirmButton:false,timer:4500,timerProgressBar:true,background:'var(--card-bg)',color:'#fff',text:" . Json::htmlEncode(Yii::t('app', 'If an account exists for that email, a reset link has been sent.')) . "});"
    );
    ?>
<?php elseif ($error): ?>
    <?php
    $this->registerJs(
        "Swal.fire({icon:'error',toast:true,position:'top-end',showConfirmButton:false,timer:4500,timerProgressBar:true,background:'var(--card-bg)',color:'#fff',text:" . Json::htmlEncode($error) . "});"
    );
    ?>
<?php endif; ?>

<div class="auth-page">
    <div class="auth-card">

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
            <?= Html::beginForm(['/site/forgot-password'], 'post') ?>
            <div class="auth-input-group">
                <label class="form-label small text-secondary"><?= Yii::t('app', 'Email') ?></label>
                <input type="email" name="email" value="<?= Html::encode($email) ?>"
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
