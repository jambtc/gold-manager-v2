<?php

/** @var yii\web\View $this */
/** @var string $token */
/** @var string $error */

use yii\helpers\Html;
use yii\helpers\Json;

$this->title = Yii::t('app', 'Reset password');
?>

<?php if ($error): ?>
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
        <p class="auth-subtitle"><?= Yii::t('app', 'Choose your new password') ?></p>

        <?= Html::beginForm(['/site/reset-password', 'token' => $token], 'post') ?>
        <div class="auth-input-group">
            <label class="form-label small text-secondary">
                <?= Yii::t('app', 'New password') ?> <span class="text-muted-gm" style="font-size:.75em"><?= Yii::t('app', '(minimum 6 characters)') ?></span>
            </label>
            <input type="password" name="password" class="form-control" placeholder="••••••••" required autofocus>
        </div>
        <div class="auth-input-group">
            <label class="form-label small text-secondary"><?= Yii::t('app', 'Confirm password') ?></label>
            <input type="password" name="passwordConfirm" class="form-control" placeholder="••••••••" required>
        </div>
        <button type="submit" class="btn-auth"><?= Yii::t('app', 'Set new password') ?></button>
        <?= Html::endForm() ?>

        <hr class="auth-divider">
        <div class="auth-footer">
            <?= Html::a('← ' . Yii::t('app', 'Back to login'), ['/site/login']) ?>
        </div>

    </div>
</div>
