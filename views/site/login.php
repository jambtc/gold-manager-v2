<?php

/** @var yii\web\View $this */
/** @var app\models\LoginForm $model */

use yii\bootstrap5\ActiveForm;
use yii\bootstrap5\Html;

$this->title = Yii::t('app', 'Login');
?>

<div class="auth-page">
    <div class="auth-card">
        <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

        <a href="<?= Yii::$app->homeUrl ?>" class="auth-logo">
            GOLD <span>MANAGER</span>
        </a>
        <p class="auth-subtitle"><?= Yii::t('app', 'Log in to your account to continue') ?></p>

        <?php $form = ActiveForm::begin([
            'id'          => 'login-form',
            'options'     => ['novalidate' => true],
            // Issue #37: tie each error message to its input for screen readers.
            'fieldConfig' => static function (\yii\base\Model $model, string $attribute): array {
                $errorId = Html::getInputId($model, $attribute) . '-error';
                return [
                    'inputOptions' => ['aria-describedby' => $errorId],
                    'errorOptions' => ['id' => $errorId, 'aria-live' => 'polite'],
                ];
            },
        ]); ?>

        <div class="auth-input-group">
            <?= $form->field($model, 'username', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class'       => 'form-control',
                    'placeholder' => Yii::t('app', 'your username or email'),
                    'autofocus'   => true,
                ],
            ])->label(Yii::t('app', 'Username or email')) ?>
        </div>

        <div class="auth-input-group">
            <?= $form->field($model, 'password', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class'       => 'form-control',
                    'placeholder' => '••••••••',
                ],
            ])->passwordInput()->label(Yii::t('app', 'Password')) ?>
        </div>

        <div class="mb-3">
            <?= $form->field($model, 'rememberMe')->checkbox([
                'labelOptions' => ['class' => 'form-check-label text-secondary small'],
            ])->label(Yii::t('app', 'Remember me')) ?>
        </div>

        <?= Html::submitButton(Yii::t('app', 'Login'), ['class' => 'btn-auth', 'name' => 'login-button']) ?>

        <?php ActiveForm::end(); ?>

        <hr class="auth-divider">

        <div class="auth-footer auth-footer--tight">
            <?= Html::a(Yii::t('app', 'Forgot your password?'), ['/site/forgot-password'], ['class' => 'text-gold']) ?>
        </div>
        <div class="auth-footer">
            <?= Yii::t('app', 'Don\'t have an account?') ?> <?= Html::a(Yii::t('app', 'Register now'), ['/site/register']) ?>
        </div>

    </div>
</div>
