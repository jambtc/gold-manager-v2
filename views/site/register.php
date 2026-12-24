<?php

/** @var yii\web\View $this */
/** @var app\models\RegisterForm $model */

use yii\bootstrap5\ActiveForm;
use yii\bootstrap5\Html;

$this->title = Yii::t('app', 'Create account');
?>

<div class="auth-page">
    <div class="auth-card auth-card--wide">
        <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

        <a href="<?= Yii::$app->homeUrl ?>" class="auth-logo">
            GOLD <span>MANAGER</span>
        </a>
        <p class="auth-subtitle"><?= Yii::t('app', 'Register and take control of your team') ?></p>

        <div class="auth-badge auth-badge--block">
            <i class="bi bi-info-circle" aria-hidden="true"></i>
            <?= Yii::t('app', 'Your team will be automatically generated in Serie C of the selected country') ?>
        </div>

        <?php $form = ActiveForm::begin([
            'id'          => 'register-form',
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
            <?= $form->field($model, 'countryCode', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class' => 'form-select',
                ],
            ])->dropDownList($model->countryOptions())->label(Yii::t('app', 'Country')) ?>
        </div>

        <div class="auth-input-group">
            <?= $form->field($model, 'username', [
                'template'     => "{label}\n{input}\n{hint}\n{error}",
                'labelOptions' => [],
                // Issue #36: the rule lives in a hint, the placeholder stays short enough for 390px.
                'hintOptions'  => ['class' => 'form-text', 'id' => 'registerform-username-hint'],
                'inputOptions' => [
                    'class'            => 'form-control',
                    'placeholder'      => Yii::t('app', 'your username'),
                    'autofocus'        => true,
                    'aria-describedby' => 'registerform-username-hint registerform-username-error',
                ],
            ])->hint(Yii::t('app', 'Choose a username (letters, numbers, _)'))->label(Yii::t('app', 'Username')) ?>
        </div>

        <div class="auth-input-group">
            <?= $form->field($model, 'email', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class'       => 'form-control',
                    'type'        => 'email',
                    'placeholder' => Yii::t('app', 'your@email.com'),
                ],
            ])->label(Yii::t('app', 'Email')) ?>
        </div>

        <div class="auth-input-group">
            <?= $form->field($model, 'password', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class'       => 'form-control',
                    'placeholder' => Yii::t('app', 'Minimum 6 characters'),
                ],
            ])->passwordInput()->label(Yii::t('app', 'Password')) ?>
        </div>

        <div class="auth-input-group">
            <?= $form->field($model, 'passwordConfirm', [
                'template'     => "{label}\n{input}\n{error}",
                'labelOptions' => [],
                'inputOptions' => [
                    'class'       => 'form-control',
                    'placeholder' => Yii::t('app', 'Repeat password'),
                ],
            ])->passwordInput()->label(Yii::t('app', 'Confirm password')) ?>
        </div>

        <?= Html::submitButton(Yii::t('app', 'Register & Get on the pitch'), ['class' => 'btn-auth', 'name' => 'register-button']) ?>

        <?php ActiveForm::end(); ?>

        <hr class="auth-divider">

        <div class="auth-footer">
            <?= Yii::t('app', 'Already have an account?') ?> <?= Html::a(Yii::t('app', 'Login'), ['/site/login']) ?>
        </div>

    </div>
</div>
